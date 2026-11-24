<?php
// G26（2026-11-24 使用者同意）：座位安排「輸出場地圖」列印頁（唯讀，不寫入資料庫）。
// A4 直式；每頁上方為場地配置圖（座標與 assets/js/seating-floorplan.js position() 相同），本頁 4 桌以橘色標示；
// 下方 2×2 列出該 4 桌賓客，人數口徑與「輸出總表」（seats_print.php）相同。
// 分頁依場地位置順序（主桌 1、2～21 桌、備桌）每 4 桌一頁；未對應場地位置的桌次接在後面（不標示），最後為尚未安排座位名單。
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_lists.php';
require_once __DIR__ . '/../includes/wedding_info.php';
requireLogin();
requirePermission('seats');
session_write_close();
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
        $cards[(int)$t['id']] = ['head' => true, 'name' => $t['name'], 'filled' => $filled, 'capacity' => (int)$t['capacity'], 'couple' => $couple, 'groups' => $groups, 'baby' => []];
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
    $cards[(int)$t['id']] = ['head' => false, 'name' => $t['name'], 'filled' => max(0, $filled + babySeatPenalty($babySeats)), 'capacity' => (int)$t['capacity'],
                'couple' => null, 'groups' => $groups, 'baby' => $babySeats > 0 ? [$babySeats, $baby] : []];
}

$unRows = sp_guests($db, $guestSql, "g.rsvp_status = 'confirmed' AND g.table_id IS NULL AND (g.headcount - g.head_table_count) > 0", [$wid]);
$unassigned = sp_group($unRows, $sides, static fn($r) => (int)$r['headcount'] - (int)$r['head_table_count']);


// 場地對應：位置 1 固定主桌；2～22 只接受一般桌，同一桌只取第一個位置（與場地圖畫面規則相同）
$fp = $db->prepare('SELECT mapping_json FROM seating_floorplans WHERE wedding_id = ?');
$fp->execute([$wid]);
$mapping = json_decode((string)($fp->fetchColumn() ?: '{}'), true);
if (!is_array($mapping)) $mapping = [];
$slotTable = [];
$usedIds = [];
foreach ($cards as $id => $c) if ($c['head']) { $slotTable[1] = $id; $usedIds[$id] = true; break; }
for ($slot = 2; $slot <= 22; $slot++) {
    $id = (int)($mapping[(string)$slot] ?? 0);
    if ($id > 0 && isset($cards[$id]) && !$cards[$id]['head'] && !isset($usedIds[$id])) { $slotTable[$slot] = $id; $usedIds[$id] = true; }
}
function smp_label(int $slot): string { return $slot === 1 ? '主桌' : ($slot === 22 ? '備桌' : $slot . ' 桌'); }
function smp_badge(int $slot): string { return $slot === 1 ? '主' : ($slot === 22 ? '備' : (string)$slot); }
function smp_pos(int $slot): array {
    if ($slot === 1) return [50, 18];
    if ($slot <= 6) return [83, 26 + ($slot - 2) * 13];
    if ($slot <= 11) return [64, 37 + ($slot - 7) * 13];
    if ($slot <= 16) return [35, 37 + ($slot - 12) * 13];
    if ($slot <= 21) return [13, 30 + ($slot - 17) * 14];
    return [83, 91];
}

// 頁面：每頁 4 桌。項目＝[位置或 null, 桌卡]
$mapItems = [];
foreach ($slotTable as $slot => $id) $mapItems[] = [$slot, $cards[$id]];
$mapPages = [];
foreach (array_chunk($mapItems, 4) as $chunk) $mapPages[] = ['mapped' => true, 'items' => $chunk];
$rest = [];
foreach ($cards as $id => $c) if (!isset($usedIds[$id])) $rest[] = [null, $c];
foreach (array_chunk($rest, 4) as $chunk) $mapPages[] = ['mapped' => false, 'items' => $chunk];
if (!$mapPages) $mapPages[] = ['mapped' => true, 'items' => []];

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
$total = count($mapPages) + count($unPages);

$title = wedding_site_title($wedding);
$date  = !empty($wedding['wedding_date']) ? date('Y/m/d', strtotime($wedding['wedding_date'])) : '';
$venue = trim((string)($wedding['venue'] ?? ''));
$now   = (new DateTime('now', new DateTimeZone('Asia/Taipei')))->format('Y/m/d H:i');
$file  = '場地圖桌次_' . (new DateTime('now', new DateTimeZone('Asia/Taipei')))->format('Ymd');
$unPeople = 0; $unGroups = 0;
foreach ($unassigned as $g) { $unGroups += count($g); foreach ($g as $x) $unPeople += $x[1]; }

function sp_header(string $main, string $sub, string $now, int $no, int $total, string $extra = ''): string {
    return '<header class="sp-head"><div><div class="sp-title">' . sp_h($main) . '</div><div class="sp-sub">' . sp_h($sub) . '</div></div>'
         . '<div class="sp-meta">' . ($extra !== '' ? '<div class="sp-this">' . sp_h($extra) . '</div>' : '') . '<div>輸出時間 ' . sp_h($now) . '</div><div>第 ' . $no . ' 頁／共 ' . $total . ' 頁</div></div></header>';
}
function smp_map(array $slotTable, array $cards, array $hlSlots): string {
    $out = '<div class="vmap"><div class="v-stage">舞　台</div><div class="v-service">備餐區</div><div class="v-aisle"><span>進場走道</span></div><div class="v-door">入口</div>';
    for ($slot = 1; $slot <= 22; $slot++) {
        [$x, $y] = smp_pos($slot);
        $id = $slotTable[$slot] ?? null;
        $cls = 'vt' . ($id === null ? ' vt-empty' : '') . (in_array($slot, $hlSlots, true) ? ' vt-hl' : ($hlSlots ? ' vt-dim' : ''));
        $out .= '<div class="' . $cls . '" style="left:' . $x . '%;top:' . $y . '%"><b>' . sp_h(smp_label($slot)) . '</b><small>'
              . sp_h($id !== null ? (string)$cards[$id]['name'] : '未對應') . '</small></div>';
    }
    return $out . '</div>';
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

.sheet { gap: 3mm; }
.sp-this { font-weight: 600; color: #8A5530; }
.vmap { position: relative; height: 92mm; flex-shrink: 0; border: 0.5mm solid #E6DCC8; background: #FBF8F3; border-radius: 1mm; }
.v-stage { position: absolute; left: 35%; top: 0; width: 30%; height: 7mm; background: #F3EBDD; display: grid; place-items: center; color: #957341; font-size: 9pt; letter-spacing: 4px; }
.v-service { position: absolute; right: 0; top: 0; background: #F3EBDD; padding: 1mm 2mm; font-size: 7.5pt; color: #74695C; }
.v-aisle { position: absolute; left: 47%; top: 29%; bottom: 3%; width: 7%; background: #F3EBDD; display: flex; align-items: center; justify-content: center; }
.v-aisle span { writing-mode: vertical-rl; font-size: 8pt; color: #74695C; letter-spacing: 3px; }
.v-door { position: absolute; bottom: -2mm; left: 44%; width: 13%; background: #fff; text-align: center; font-size: 7.5pt; color: #957341; }
.vt { position: absolute; transform: translate(-50%, -50%); width: 17%; height: 12.5%; border: 0.3mm solid #CDBB9A; border-radius: 50%; background: #fff;
  display: flex; flex-direction: column; align-items: center; justify-content: center; line-height: 1.15; padding: 0 1mm; }
.vt b { font-size: 8.5pt; }
.vt small { font-size: 6.5pt; color: #74695C; max-width: 100%; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
.vt-empty { border-style: dashed; background: transparent; }
.vt-dim { opacity: 0.4; }
.vt-hl { background: #C98B5A; border: 0.6mm solid #8A5530; color: #fff; opacity: 1; }
.vt-hl small { color: #fff; }
.legend { font-size: 8.5pt; color: #5E5448; display: flex; gap: 5mm; align-items: center; }
.legend i { display: inline-block; width: 3.2mm; height: 3.2mm; border-radius: 50%; vertical-align: -0.5mm; margin-right: 1mm; background: #C98B5A; }
.legend i.o { background: #fff; border: 0.3mm solid #CDBB9A; opacity: .6; }
.mgrid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); grid-template-rows: repeat(2, minmax(0, 1fr)); gap: 3mm; flex: 1; min-height: 0; }
.mcard { overflow: hidden; min-height: 0; }
.mcard .card-name { font-size: 12.5pt; display: flex; align-items: center; gap: 1.6mm; }
.mcard .row { font-size: 10.5pt; }
.mcard .side { font-size: 9pt; }
.mcard .note { min-height: 6mm; font-size: 9pt; }
.no { flex-shrink: 0; width: 6mm; height: 6mm; border-radius: 50%; background: #C98B5A; color: #fff; display: grid; place-items: center; font-size: 8.5pt; font-weight: 600; }
.mnote { font-size: 10pt; color: #5E5448; }
</style>
</head>
<body>
<div class="sp-bar"><button type="button" onclick="window.print()">列印／另存 PDF</button><button type="button" class="ghost" onclick="window.close()">關閉</button></div>
<?php foreach ($mapPages as $i => $pg): ?>
<?php $hl = $pg['mapped'] ? array_map(static fn($it) => $it[0], $pg['items']) : []; ?>
<section class="sheet">
  <?= sp_header($title . '　場地圖桌次', trim($date . '　' . $venue), $now, $i + 1, $total,
        $pg['mapped'] ? ($hl ? '本頁：' . implode('、', array_map('smp_label', $hl)) : '') : '本頁：未放上場地圖的桌次') ?>
  <?= smp_map($slotTable, $cards, $hl) ?>
  <?php if ($pg['mapped']): ?>
  <div class="legend"><span><i></i>本頁桌次</span><span><i class="o"></i>其他桌次</span></div>
  <?php else: ?>
  <div class="mnote">以下桌次尚未在「設定桌次對應」放上場地位置，場地圖不標示。</div>
  <?php endif; ?>
  <?php if (!$pg['items']): ?>
  <div class="empty">尚未設定任何桌次。</div>
  <?php else: ?>
  <div class="mgrid">
  <?php foreach ($pg['items'] as [$slot, $c]): ?>
    <div class="card mcard">
      <div class="card-top"><div class="card-name"><?php if ($slot !== null): ?><span class="no"><?= sp_h(smp_badge($slot)) ?></span><?= sp_h(smp_label($slot)) ?><?php endif; ?><?php if ($slot === null || preg_replace('/\s+/u', '', (string)$c['name']) !== preg_replace('/\s+/u', '', smp_label($slot))): ?><?= $slot !== null ? '　' : '' ?><?= sp_h($c['name']) ?><?php endif; ?></div><div class="card-cnt"><?= (int)$c['filled'] ?>／<?= (int)$c['capacity'] ?> 位</div></div>
      <div class="mbody">
      <?php if ($c['couple'] !== null): ?>
      <div class="row"><span>新郎新娘　<?= sp_h($c['couple']) ?></span><span>2 位</span></div>
      <?php endif; ?>
      <?php foreach ($c['groups'] as $side => $list): ?>
      <div class="side"><?= sp_h($side) ?></div>
      <?php foreach ($list as [$name, $n]): ?>
      <div class="row"><span><?= sp_h($name) ?></span><span><?= (int)$n ?> 位</span></div>
      <?php endforeach; ?>
      <?php endforeach; ?>
      <?php if (!$c['groups'] && $c['couple'] === null): ?><div class="row"><span>此桌尚無賓客</span><span></span></div><?php endif; ?>
      </div>
      <div class="note">備註：<?php if ($c['baby']): ?>嬰兒座椅 <?= (int)$c['baby'][0] ?> 張（<?= sp_h(implode('、', $c['baby'][1])) ?>）<?php endif; ?></div>
    </div>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>
<?php endforeach; ?>
<?php foreach ($unPages as $j => $colsOnPage): ?>
<section class="sheet">
  <?= sp_header('尚未安排座位', '共 ' . $unGroups . ' 組、' . $unPeople . ' 位', $now, count($mapPages) + $j + 1, $total) ?>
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
// 名單過長時逐步縮小該桌字級，讓整桌留在同一張卡片內（不跨頁）
function fitCards() {
  function setSize(card, size) {
    card.querySelectorAll('.row').forEach(function (r) { r.style.fontSize = size + 'pt'; r.style.lineHeight = '1.25'; });
    card.querySelectorAll('.side').forEach(function (r) { r.style.fontSize = Math.max(7, size - 1.5) + 'pt'; r.style.marginTop = '0.3mm'; });
  }
  function shrink(card, from, min) {
    var size = from;
    setSize(card, size);
    while (card.scrollHeight > card.clientHeight + 1 && size > min) { size -= 0.5; setSize(card, size); }
  }
  document.querySelectorAll('.mcard').forEach(function (card) {
    if (card.scrollHeight <= card.clientHeight + 1) return;
    shrink(card, 10.5, 9);                                       // 先小幅縮字（不小於 9pt，長輩仍好閱讀）
    if (card.scrollHeight <= card.clientHeight + 1) return;
    var body = card.querySelector('.mbody');                     // 仍放不下：名單改兩欄，再視需要縮字
    if (body) { body.style.columnCount = 2; body.style.columnGap = '4mm'; body.querySelectorAll('.row,.side').forEach(function (r) { r.style.breakInside = 'avoid'; }); }
    shrink(card, 10.5, 7);
  });
}
window.addEventListener('load', function () { fitCards(); setTimeout(function () { window.print(); }, 400); });
</script>
</body>
</html>
