<?php
// G19（2026-11-09 使用者同意）：座位安排「輸出總表」列印頁（唯讀，不寫入資料庫）。
// 開啟後跳出瀏覽器列印視窗，選「另存為 PDF」即可給長輩確認；A4 直式，每頁最多 6 桌，桌卡不跨頁。
// 數字與座位安排頁一致：一般桌人數＝headcount−head_table_count（大於 0 才列）、已坐含嬰兒座椅調整；
// 主桌＝新郎新娘 2 位＋指定主桌人數；尚未安排＝已確認出席、仍有人數未排一般桌（與 G18 未安排統計同口徑）。
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_lists.php';
require_once __DIR__ . '/../includes/wedding_info.php';
requireLogin();
requirePermission('seats');
$db  = getDB();
$wid = currentWeddingId();

function sp_h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

$w = $db->prepare('SELECT * FROM weddings WHERE id = ?');
$w->execute([$wid]);
$wedding = $w->fetch() ?: [];

// 男方／女方等最上層分類，依關係設定的排列順序；沒有分類的放最後「未分類」
$sides = [];
foreach (admin_list_options($db) as $opt) $sides[$opt['id']] = $opt['label'];

$guestSql = "SELECT g.id, g.name, g.relation_type_id, g.headcount, g.head_table_count, g.table_id, g.baby_seat, g.baby_seat_count,
        leaf.types AS leaf_types, leaf.main_id AS leaf_main, top.types AS top_types
    FROM guests g LEFT JOIN whos leaf ON leaf.id = g.relation_type_id LEFT JOIN whos top ON top.id = leaf.main_id
    WHERE g.wedding_id = ? AND %s ORDER BY g.name, g.id";
function sp_guests(PDO $db, string $sql, string $where, array $args): array {
    $st = $db->prepare(sprintf($sql, $where));
    $st->execute($args);
    return $st->fetchAll();
}
// 依分類分組：[分類名稱 => [[姓名, 人數], …]]，分類順序依關係設定
function sp_group(array $rows, array $sides, callable $count): array {
    $by = [];
    foreach ($rows as $r) {
        $n = $count($r);
        if ($n <= 0) continue;
        [$side] = admin_list_classify($r);
        $by[$side][] = [(string)$r['name'], $n];
    }
    $out = [];
    foreach ($sides as $id => $label) if (!empty($by[$id])) $out[$label] = $by[$id];
    return $out;
}

$tables = $db->prepare('SELECT id, name, capacity, is_head_table FROM tables_setup WHERE wedding_id = ? ORDER BY is_head_table DESC, sort_order, id');
$tables->execute([$wid]);
$cards = [];
foreach ($tables->fetchAll() as $t) {
    if ((int)$t['is_head_table'] === 1) {
        $rows = sp_guests($db, $guestSql, 'g.head_table_count > 0', [$wid]);
        $groups = sp_group($rows, $sides, static fn($r) => (int)$r['head_table_count']);
        $filled = 2 + array_sum(array_map(static fn($r) => (int)$r['head_table_count'], $rows));
        $couple = trim((string)($wedding['groom'] ?? '')) . '、' . trim((string)($wedding['bride'] ?? ''));
        $cards[] = ['name' => $t['name'], 'filled' => $filled, 'capacity' => (int)$t['capacity'], 'couple' => $couple, 'groups' => $groups, 'baby' => []];
        continue;
    }
    $rows = sp_guests($db, $guestSql, 'g.table_id = ?', [$wid, (int)$t['id']]);
    $groups = sp_group($rows, $sides, static fn($r) => (int)$r['headcount'] - (int)$r['head_table_count']);
    $filled = 0; $babySeats = 0; $baby = [];
    foreach ($rows as $r) {
        $filled += (int)$r['headcount'] - (int)$r['head_table_count'];
        if ((int)$r['baby_seat'] === 1) {
            $babySeats += (int)$r['baby_seat_count'];
            $baby[] = $r['name'] . ' ' . (int)$r['baby_seat_count'] . ' 張';
        }
    }
    $cards[] = ['name' => $t['name'], 'filled' => max(0, $filled + babySeatPenalty($babySeats)), 'capacity' => (int)$t['capacity'],
                'couple' => null, 'groups' => $groups, 'baby' => $babySeats > 0 ? [$babySeats, $baby] : []];
}

$unRows = sp_guests($db, $guestSql, "g.rsvp_status = 'confirmed' AND g.table_id IS NULL AND (g.headcount - g.head_table_count) > 0", [$wid]);
$unassigned = sp_group($unRows, $sides, static fn($r) => (int)$r['headcount'] - (int)$r['head_table_count']);

// 分頁：每頁最多 6 桌、兩欄；依每桌行數估算高度，放不下就換頁，桌卡不跨頁（單位 mm）
function sp_card_height(array $c): float {
    $lines = ($c['couple'] !== null ? 1 : 0);
    foreach ($c['groups'] as $g) $lines += 1 + count($g);
    if ($c['baby']) $lines += intdiv(count($c['baby'][1]), 3);   // 嬰兒座椅備註較長時會換行
    return 15 + 6.4 * $lines + 12;          // 標題列＋每行＋備註列（mm，略估大一點以免裁切）
}
$pages = []; $page = []; $used = 0.0; $AVAIL = 245.0; $GAP = 4.0;
foreach (array_chunk($cards, 2) as $pair) {               // 兩桌一列，同列取較高的那桌
    $rowH = max(array_map('sp_card_height', $pair));
    if ($page && (count($page) >= 6 || $used + $GAP + $rowH > $AVAIL)) { $pages[] = $page; $page = []; $used = 0.0; }
    $used += ($page ? $GAP : 0) + $rowH;
    foreach ($pair as $c) $page[] = $c;
}
if ($page) $pages[] = $page;

// 尚未安排：兩欄、每欄最多 SP_UN_LINES 行，分類標題佔一行；放不下就接下一欄／下一頁（標題加「續」）
const SP_UN_LINES = 32;
$unCols = []; $col = []; $lines = 0;
foreach ($unassigned as $side => $list) {
    $label = $side;
    foreach ($list as $k => $item) {
        if ($k === 0 || $lines === 0) {
            if ($lines + 2 > SP_UN_LINES) { $unCols[] = $col; $col = []; $lines = 0; }
            $col[] = ['side', $k === 0 ? $label : $label . '（續）', $k === 0 ? array_sum(array_column($list, 1)) : null];
            $lines++;
        }
        $col[] = ['row', $item[0], $item[1]];
        $lines++;
        if ($lines >= SP_UN_LINES) { $unCols[] = $col; $col = []; $lines = 0; }
    }
}
if ($col) $unCols[] = $col;
$unPages = $unCols ? array_chunk($unCols, 2) : [[]];
$total = count($pages) + count($unPages);

$title = wedding_site_title($wedding);
$date  = !empty($wedding['wedding_date']) ? date('Y/m/d', strtotime($wedding['wedding_date'])) : '';
$venue = trim((string)($wedding['venue'] ?? ''));
$now   = (new DateTime('now', new DateTimeZone('Asia/Taipei')))->format('Y/m/d H:i');
$file  = '桌次安排_' . (new DateTime('now', new DateTimeZone('Asia/Taipei')))->format('Ymd');
$unPeople = 0; $unGroups = 0;
foreach ($unassigned as $g) { $unGroups += count($g); foreach ($g as $x) $unPeople += $x[1]; }

function sp_header(string $main, string $sub, string $now, int $no, int $total): string {
    return '<header class="sp-head"><div><div class="sp-title">' . sp_h($main) . '</div><div class="sp-sub">' . sp_h($sub) . '</div></div>'
         . '<div class="sp-meta"><div>輸出時間 ' . sp_h($now) . '</div><div>第 ' . $no . ' 頁／共 ' . $total . ' 頁</div></div></header>';
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= sp_h($file) ?></title>
<style>
@page { size: A4 portrait; margin: 0; }
* { box-sizing: border-box; }
html, body { margin: 0; background: #E9E4DA; color: #2E2924; font-family: 'PingFang TC', 'Microsoft JhengHei', 'Noto Sans TC', 'Heiti TC', sans-serif;
  -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.sp-bar { position: sticky; top: 0; z-index: 2; display: flex; justify-content: center; gap: 10px; padding: 10px; background: #fff; border-bottom: 1px solid #E6DCC8; }
.sp-bar button { font: inherit; font-size: 15px; padding: 8px 18px; border-radius: 999px; border: 1px solid #9C7F52; background: #9C7F52; color: #fff; cursor: pointer; }
.sp-bar button.ghost { background: transparent; color: #3D362E; border-color: #D9C6A5; }
.sheet { width: 210mm; height: 297mm; margin: 12px auto; padding: 11mm 11mm 9mm; background: #fff; display: flex; flex-direction: column; gap: 5mm; overflow: hidden; }
.sp-head { display: flex; justify-content: space-between; align-items: flex-end; border-bottom: 0.45mm solid #9C7F52; padding-bottom: 2.6mm; }
.sp-title { font-size: 20pt; font-weight: 600; }
.sp-sub, .sp-meta { font-size: 11pt; color: #5E5448; margin-top: 1mm; }
.sp-meta { text-align: right; }
.grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 4mm; align-items: stretch; }
.card { border: 0.4mm solid #CDBB9A; border-radius: 2.6mm; padding: 2.6mm 3.6mm; display: flex; flex-direction: column; gap: 0.6mm; break-inside: avoid; }
.card-top { display: flex; justify-content: space-between; align-items: baseline; border-bottom: 0.25mm solid #E6DCC8; padding-bottom: 1.5mm; }
.card-name { font-size: 15pt; font-weight: 600; }
.card-cnt { font-size: 11.5pt; color: #5E5448; white-space: nowrap; }
.side { font-size: 10pt; font-weight: 600; color: #7A6340; margin-top: 0.6mm; }
.row { display: flex; justify-content: space-between; gap: 3mm; font-size: 12pt; line-height: 1.3; }
.row span:last-child { white-space: nowrap; }
.note { margin-top: auto; border-top: 0.25mm dashed #CDBB9A; padding-top: 1.5mm; min-height: 9mm; font-size: 10pt; color: #5E5448; }
.un-grid { align-items: start; }
.un-col { display: flex; flex-direction: column; gap: 0.8mm; }
.un-side { display: flex; justify-content: space-between; font-size: 13pt; font-weight: 600; border-bottom: 0.25mm solid #E6DCC8; padding: 1mm 0; margin-top: 1mm; }
.un-side span:last-child { font-size: 11pt; font-weight: 400; color: #5E5448; }
.un-row { display: grid; grid-template-columns: minmax(0, 1fr) 14mm 30mm; gap: 2mm; font-size: 12pt; line-height: 1.3; }
.un-row .sug { border-bottom: 0.25mm solid #CDBB9A; font-size: 10pt; color: #6B6052; }
.empty { font-size: 12pt; color: #5E5448; }
@media print {
  html, body { background: #fff; }
  .sp-bar { display: none; }
  .sheet { margin: 0; break-after: page; }
  .sheet:last-child { break-after: auto; }
}
</style>
</head>
<body>
<div class="sp-bar"><button type="button" onclick="window.print()">列印／另存 PDF</button><button type="button" class="ghost" onclick="window.close()">關閉</button></div>
<?php foreach ($pages as $i => $cardsOnPage): ?>
<section class="sheet">
  <?= sp_header($title . '　桌次安排', trim($date . '　' . $venue), $now, $i + 1, $total) ?>
  <div class="grid">
  <?php foreach ($cardsOnPage as $c): ?>
    <div class="card">
      <div class="card-top"><div class="card-name"><?= sp_h($c['name']) ?></div><div class="card-cnt"><?= (int)$c['filled'] ?>／<?= (int)$c['capacity'] ?> 位</div></div>
      <?php if ($c['couple'] !== null): ?>
      <div class="row"><span>新郎新娘　<?= sp_h($c['couple']) ?></span><span>2 位</span></div>
      <?php endif; ?>
      <?php foreach ($c['groups'] as $side => $list): ?>
      <div class="side"><?= sp_h($side) ?></div>
      <?php foreach ($list as [$name, $n]): ?>
      <div class="row"><span><?= sp_h($name) ?></span><span><?= (int)$n ?> 位</span></div>
      <?php endforeach; ?>
      <?php endforeach; ?>
      <div class="note">備註：<?php if ($c['baby']): ?>嬰兒座椅 <?= (int)$c['baby'][0] ?> 張（<?= sp_h(implode('、', $c['baby'][1])) ?>）<?php endif; ?></div>
    </div>
  <?php endforeach; ?>
  </div>
</section>
<?php endforeach; ?>
<?php foreach ($unPages as $j => $colsOnPage): ?>
<section class="sheet">
  <?= sp_header('尚未安排座位', '共 ' . $unGroups . ' 組、' . $unPeople . ' 位', $now, count($pages) + $j + 1, $total) ?>
  <?php if (!$colsOnPage): ?>
  <div class="empty">全部賓客都已安排座位。</div>
  <?php else: ?>
  <div class="grid un-grid">
  <?php foreach ($colsOnPage as $colItems): ?>
    <div class="un-col">
    <?php foreach ($colItems as [$kind, $a, $b]): ?>
      <?php if ($kind === 'side'): ?>
      <div class="un-side"><span><?= sp_h($a) ?></span><span><?= $b !== null ? (int)$b . ' 位' : '' ?></span></div>
      <?php else: ?>
      <div class="un-row"><span><?= sp_h($a) ?></span><span style="text-align:right"><?= (int)$b ?> 位</span><span class="sug">建議：</span></div>
      <?php endif; ?>
    <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>
<?php endforeach; ?>
<script>
window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 400); });
</script>
</body>
</html>
