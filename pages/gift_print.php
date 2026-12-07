<?php
// G38（2026-12-07）：禮金明細表輸出（A4）。依關係分三層分組：男方／女方／其他 → 關係大分類 → 細項，可選欄位、小計與排序。
// 只讀取資料；需要禮金登記權限。
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/gift.php';
require_once __DIR__ . '/../includes/wedding_info.php';
requireLogin();
requirePermission('gift');
$db  = getDB();
$wid = currentWeddingId();

function gp_h(mixed $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function gp_bad(): never { http_response_code(400); exit('輸出條件不正確'); }
function gp_money(int $n): string { return '$' . number_format($n); }

foreach (['q', 'side', 'relation', 'method', 'rels', 'cols', 'sub', 'total', 'sort'] as $key) {
    if (isset($_GET[$key]) && !is_string($_GET[$key])) gp_bad();
}
$options = admin_list_options($db);
$q = trim($_GET['q'] ?? '');
$filter = ['q' => $q, 'side' => (string)($_GET['side'] ?? ''), 'relation' => (string)($_GET['relation'] ?? ''),
           'method' => (string)($_GET['method'] ?? ''), 'status' => ''];
$topById = [];
foreach ($options as $o) $topById[$o['id']] = $o;
if (mb_strlen($q) > 100 || !in_array($filter['method'], ['', 'cash', 'envelope', 'transfer', 'other'], true)) gp_bad();
if ($filter['side'] !== '' && !isset($topById[$filter['side']])) gp_bad();
if ($filter['relation'] !== '' && ($filter['side'] === '' || !in_array($filter['relation'], array_column($topById[$filter['side']]['children'], 'id'), true))) gp_bad();
$filtered = $q !== '' || $filter['side'] !== '' || $filter['method'] !== '';

$SIDES = ['m' => '男方', 'f' => '女方', 'o' => '其他'];
$COLS  = ['method' => '方式', 'time' => '登記時間', 'note' => '備註', 'amount' => '金額'];
$cols = isset($_GET['cols']) ? array_values(array_filter(explode(',', $_GET['cols']), 'strlen')) : ['method', 'amount'];
foreach ($cols as $c) if (!isset($COLS[$c])) gp_bad();
$cols = array_values(array_filter(array_keys($COLS), static fn($c) => in_array($c, $cols, true))); // 固定欄位順序
$showAmt = in_array('amount', $cols, true);
$sub   = ($_GET['sub'] ?? '1') === '1';
$total = ($_GET['total'] ?? '1') === '1';
$sort  = $_GET['sort'] ?? 'amount';
if (!in_array($sort, ['amount', 'name', 'time'], true)) gp_bad();

// 每筆的三層分組鍵：第一階 m／f／o、第二階大分類 id（unclassified＝未分類）、第三階細項 id（空＝直接歸在大分類）
$all = gift_summary_rows($db, $wid);
foreach ($all as &$r) {
    $r['_t1'] = $r['gift_side'] === '男方' ? 'm' : ($r['gift_side'] === '女方' ? 'f' : 'o');
    $r['_key'] = $r['_t1'] . '|' . $r['_side'] . '|' . $r['_relation'];
}
unset($r);

// rels：以逗號分隔的分組鍵，只輸出所選關係
$rels = null;
if (isset($_GET['rels']) && $_GET['rels'] !== '') {
    $keys = array_values(array_unique(explode(',', $_GET['rels'])));
    if (count($keys) > 600) gp_bad();
    foreach ($keys as $k) {
        $p = explode('|', $k);
        if (count($p) !== 3 || !isset($SIDES[$p[0]]) || !isset($topById[$p[1]])) gp_bad();
        if ($p[2] !== '' && !in_array($p[2], array_column($topById[$p[1]]['children'], 'id'), true)) gp_bad();
    }
    $rels = array_flip($keys);
}

$rows = array_values(array_filter($all, static fn($r) => admin_list_matches($r, $filter) && ($rels === null || isset($rels[$r['_key']]))));

$collator = class_exists('Collator') ? new Collator('zh_TW') : null;
$byName = static fn($a, $b) => $collator ? $collator->compare((string)$a['guest_name'], (string)$b['guest_name']) : strcmp((string)$a['guest_name'], (string)$b['guest_name']);
usort($rows, static function ($a, $b) use ($sort, $byName) {
    if ($sort === 'amount' && (int)$a['amount'] !== (int)$b['amount']) return (int)$b['amount'] <=> (int)$a['amount'];
    if ($sort === 'time' && $a['recorded_at'] !== $b['recorded_at']) return strcmp((string)$a['recorded_at'], (string)$b['recorded_at']);
    return $byName($a, $b) ?: ((int)$a['id'] <=> (int)$b['id']);
});

// 分組（順序：男方、女方、其他 → 分類設定順序 → 未細分在前、細項依設定順序）
$tree = [];
foreach ($SIDES as $t1 => $t1Label) {
    foreach ($options as $o) {
        $leaves = array_merge([''], array_column($o['children'], 'id'));
        foreach ($leaves as $leaf) {
            $items = array_values(array_filter($rows, static fn($r) => $r['_t1'] === $t1 && $r['_side'] === $o['id'] && $r['_relation'] === $leaf));
            if ($items) $tree[$t1][$o['id']][$leaf] = $items;
        }
    }
}
$childLabel = static function (string $top, string $leaf) use ($topById): string {
    foreach ($topById[$top]['children'] as $c) if ($c['id'] === $leaf) return $c['label'];
    return '';
};
$topLabel = static fn(string $t1, string $top) => $top === 'unclassified' ? $SIDES[$t1] . '・未分類' : $topById[$top]['label'];
$topShort = static fn(string $top) => $top === 'unclassified' ? '未分類' : $topById[$top]['label']; // 分組標題已在第一階之下
$sum = static fn(array $items) => array_sum(array_map(static fn($r) => (int)$r['amount'], $items));
$stat = static fn(array $items) => count($items) . ' 筆' . ($showAmt ? '・' . gp_money($sum($items)) : '');

// 輸出範圍說明（依關係選擇時）
$rangeText = '';
if ($rels !== null) {
    $parts = [];
    foreach ($SIDES as $t1 => $t1Label) foreach ($options as $o) {
        $sel = [];
        foreach (array_merge([''], array_column($o['children'], 'id')) as $leaf) if (isset($rels["$t1|{$o['id']}|$leaf"])) $sel[] = $leaf === '' ? '' : $childLabel($o['id'], $leaf);
        if (!$sel) continue;
        $named = array_values(array_filter($sel, 'strlen'));
        $parts[] = $topLabel($t1, $o['id']) . ($named ? '（' . implode('、', $named) . (count($named) < count($sel) ? '、未細分' : '') . '）' : '');
    }
    $rangeText = implode('、', $parts);
}

$st = $db->prepare('SELECT * FROM weddings WHERE id=?'); $st->execute([$wid]); $w = $st->fetch() ?: [];
$now = (new DateTime('now', new DateTimeZone('Asia/Taipei')))->format('Y/m/d H:i');
$METHOD = ['cash' => '現金', 'envelope' => '紅包', 'transfer' => '轉帳', 'other' => '其他'];
$ncol = 1 + count($cols);
$cell = static function (array $r, string $c) use ($METHOD): string {
    return match ($c) {
        'method' => '<td class="c">' . gp_h($METHOD[$r['method']] ?? $r['method']) . '</td>',
        'time'   => '<td class="c">' . gp_h($r['recorded_at'] ? date('m/d H:i', strtotime((string)$r['recorded_at'])) : '') . '</td>',
        'note'   => '<td>' . gp_h($r['note']) . '</td>',
        'amount' => '<td class="m">' . gp_money((int)$r['amount']) . '</td>',
    };
};
?>
<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>禮金明細表_<?= date('Ymd') ?></title>
<style>
@page{size:A4 portrait;margin:14mm;@bottom-right{content:"第 " counter(page) " 頁";font-size:10pt;color:#74695c}}
*{box-sizing:border-box}body{margin:0;color:#3d362e;background:#f3eee5;font-family:'Microsoft JhengHei','PingFang TC',sans-serif}
.print-tools{display:flex;justify-content:center;gap:10px;padding:12px;background:#fff;border-bottom:1px solid #d9c6a5}.print-tools button{font:inherit;padding:9px 15px;border:1px solid #9c7f52;background:#fff;border-radius:18px;color:#3d362e}
.paper{max-width:210mm;padding:14mm;margin:12px auto;background:#fff}
header{border-bottom:2px solid #9c7f52;padding-bottom:10px;display:flex;justify-content:space-between;align-items:flex-end;gap:10px}h1{font-size:20pt;margin:0 0 5px}.meta{font-size:10pt;color:#74695c}
.totals{font-size:11pt;line-height:1.8;margin:12px 0}.range{background:#f4eddf;border-radius:2mm;padding:2mm 3mm;font-size:10.5pt;line-height:1.6;margin:0 0 4mm}
table{border-collapse:collapse;width:100%;font-size:11pt}thead{display:table-header-group}
th,td{padding:7px 6px;text-align:left;border-bottom:1px solid #e6dcc8;overflow-wrap:anywhere;vertical-align:top}th{font-weight:500;background:#f4eddf}
th.c,td.c{text-align:center;white-space:nowrap}th.m,td.m{text-align:right;white-space:nowrap}
tr{break-inside:avoid}tr.g1,tr.g2,tr.g3{break-after:avoid}
tr.g1 td{font-weight:700;font-size:12.5pt;color:#5b4320;padding-top:14px;border-bottom:1.5px solid #9c7f52}
tr.g2 td{font-weight:600;color:#7a6340;background:#fbf8f2}tr.g3 td{color:#8a7d6a;padding-left:16px}
tr.st td{text-align:right;color:#5e5448;font-size:10pt;border-bottom:none;padding-top:4px}tr.st.s2 td,tr.st.s1 td{font-weight:600}
tr.tot td{font-weight:700;border-top:2px solid #9c7f52;border-bottom:none;font-size:12pt}
.empty{padding:20px;text-align:center}
@media print{body{background:#fff}.print-tools{display:none}.paper{margin:0;padding:0;max-width:none}}
@media screen and (max-width:600px){.paper{padding:12px;margin:8px 0}header{display:block}table{font-size:12px}th,td{padding:6px 4px}h1{font-size:22px}.totals{font-size:12px}}
</style></head><body>
<div class="print-tools"><button type="button" onclick="window.print()">列印／另存 PDF</button><button type="button" onclick="window.close()">關閉</button></div>
<main class="paper">
<header><div><h1>禮金明細表</h1><div class="meta"><?= gp_h(wedding_site_title($w)) ?><?= !empty($w['wedding_date']) ? ' · ' . gp_h($w['wedding_date']) : '' ?></div></div><div class="meta">輸出時間 <?= gp_h($now) ?></div></header>
<div class="totals">本次明細：<?= gp_h($stat($rows)) ?><?= $filtered ? '（依目前篩選條件）' : ($rels !== null ? '（依關係範圍）' : '') ?><?php if ($showAmt && ($filtered || $rels !== null)): ?><br>全部禮金：<?= gp_h($stat($all)) ?><?php endif; ?></div>
<?php if ($rels !== null): ?><div class="range">輸出範圍：<?= gp_h($rangeText) ?></div><?php endif; ?>
<table><thead><tr><th>賓客</th><?php foreach ($cols as $c): ?><th class="<?= $c === 'amount' ? 'm' : ($c === 'note' ? '' : 'c') ?>"><?= $COLS[$c] ?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($tree as $t1 => $tops):
    $t1Items = array_merge(...array_map(static fn($l) => array_merge(...array_values($l)), array_values($tops))); ?>
<tr class="g1"><td colspan="<?= $ncol ?>"><?= gp_h($SIDES[$t1]) ?></td></tr>
<?php foreach ($tops as $top => $leaves): $topItems = array_merge(...array_values($leaves)); $hasChildren = count(array_filter(array_keys($leaves), 'strlen')) > 0; ?>
<tr class="g2"><td colspan="<?= $ncol ?>"><?= gp_h($topShort((string)$top)) ?></td></tr>
<?php foreach ($leaves as $leaf => $items): $leaf = (string)$leaf; $showHead = $leaf !== '' || $hasChildren; ?>
<?php if ($showHead): ?><tr class="g3"><td colspan="<?= $ncol ?>"><?= gp_h($leaf === '' ? '未細分' : $childLabel((string)$top, $leaf)) ?></td></tr><?php endif; ?>
<?php foreach ($items as $r): ?><tr><td><?= gp_h($r['guest_name']) ?></td><?php foreach ($cols as $c) echo $cell($r, $c); ?></tr>
<?php endforeach; ?>
<?php if ($sub && $showHead && count($leaves) > 1): // 只有一組時與大分類小計相同，不重複 ?><tr class="st"><td colspan="<?= $ncol ?>"><?= gp_h(($leaf === '' ? '未細分' : $childLabel((string)$top, $leaf)) . ' 小計 ' . $stat($items)) ?></td></tr><?php endif; ?>
<?php endforeach; ?>
<?php if ($sub): ?><tr class="st s2"><td colspan="<?= $ncol ?>"><?= gp_h($topShort((string)$top) . ' 小計 ' . $stat($topItems)) ?></td></tr><?php endif; ?>
<?php endforeach; ?>
<?php if ($sub && count($tops) > 1): // 只有一個大分類時與其小計相同，不重複 ?><tr class="st s1"><td colspan="<?= $ncol ?>"><?= gp_h($SIDES[$t1] . ' 小計 ' . $stat($t1Items)) ?></td></tr><?php endif; ?>
<?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="<?= $ncol ?>" class="empty">沒有符合條件的禮金紀錄</td></tr><?php endif; ?>
<?php if ($total && $rows): ?><tr class="tot"><td colspan="<?= $showAmt ? $ncol - 1 : $ncol ?>">總計 <?= count($rows) ?> 筆</td><?php if ($showAmt): ?><td class="m"><?= gp_money($sum($rows)) ?></td><?php endif; ?></tr><?php endif; ?>
</tbody></table>
</main>
<script>window.addEventListener('load',()=>{document.fonts.ready.then(()=>window.print())});</script>
</body></html>
