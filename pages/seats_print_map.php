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

// G35（2026-12-02 使用者同意）：輸出選項（網址參數 1／0）。未帶參數時維持原本的完整版（含賓客名單）。
// guests=0 時完全不輸出任何賓客姓名（給飯店用）：不分組姓名、不列嬰兒椅姓名、不列尚未安排名單。
function smp_opt(string $k, bool $def): bool { return isset($_GET[$k]) && is_string($_GET[$k]) ? $_GET[$k] === '1' : $def; }
$optName   = smp_opt('name', true);
$optCount  = smp_opt('count', true);
$optVeg    = smp_opt('veg', false);
$optBaby   = smp_opt('baby', true);
$optGuests = smp_opt('guests', true);

function sp_h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

$w = $db->prepare('SELECT * FROM weddings WHERE id = ?');
$w->execute([$wid]);
$wedding = $w->fetch() ?: [];

// 男方／女方等最上層分類，依關係設定的排列順序；沒有分類的放最後「未分類」
$sides = [];
foreach (admin_list_options($db) as $opt) $sides[$opt['id']] = $opt['label'];

$guestSql = "SELECT g.id, g.name, g.relation_type_id, g.headcount, g.head_table_count, g.table_id, g.baby_seat, g.baby_seat_count, g.meal_pref, g.veg_count,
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
        $veg = 0;   // 素食：全素＝在主桌的人數；葷素混合＝素食人數先算在一般桌，剩下的才算主桌
        foreach ($rows as $r) { $hd = (int)$r['head_table_count']; $st = max(0, (int)$r['headcount'] - $hd);
            if ($r['meal_pref'] === 'vegetarian') $veg += $hd; elseif ($r['meal_pref'] === 'mixed') $veg += min($hd, max(0, (int)$r['veg_count'] - $st)); }
        if (!$optGuests) $groups = [];
        $couple = trim((string)($wedding['groom'] ?? '')) . '、' . trim((string)($wedding['bride'] ?? ''));
        $cards[(int)$t['id']] = ['head' => true, 'name' => $t['name'], 'filled' => $filled, 'capacity' => (int)$t['capacity'], 'couple' => $couple, 'groups' => $groups, 'baby' => [], 'veg' => $veg, 'babyCount' => 0];
        continue;
    }
    $rows = sp_guests($db, $guestSql, 'g.table_id = ?', [$wid, (int)$t['id']]);
    $groups = sp_group($rows, $sides, static fn($r) => (int)$r['headcount'] - (int)$r['head_table_count']);
    $filled = 0; $babySeats = 0; $baby = []; $veg = 0;
    foreach ($rows as $r) {
        $filled += (int)$r['headcount'] - (int)$r['head_table_count'];
        $st = max(0, (int)$r['headcount'] - (int)$r['head_table_count']);
        if ($r['meal_pref'] === 'vegetarian') $veg += $st; elseif ($r['meal_pref'] === 'mixed') $veg += min($st, max(0, (int)$r['veg_count']));
        if ((int)$r['baby_seat'] === 1) {
            $babySeats += (int)$r['baby_seat_count'];
            $baby[] = $r['name'] . ' ' . (int)$r['baby_seat_count'] . ' 張';
        }
    }
    $cards[(int)$t['id']] = ['head' => false, 'name' => $t['name'], 'filled' => max(0, $filled + babySeatPenalty($babySeats)), 'capacity' => (int)$t['capacity'],
                'couple' => null, 'groups' => $optGuests ? $groups : [], 'baby' => $babySeats > 0 ? [$babySeats, $optGuests ? $baby : []] : [],
                'veg' => $veg, 'babyCount' => $babySeats];
}

$unRows = $optGuests ? sp_guests($db, $guestSql, "g.rsvp_status = 'confirmed' AND g.table_id IS NULL AND (g.headcount - g.head_table_count) > 0", [$wid]) : [];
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
// G35：不含賓客名單時，改為「場地圖＋桌次對照表」：第一頁 26 列（兩欄），之後每頁 80 列
$hotelRows = [];
foreach ($slotTable as $slot => $id) $hotelRows[] = [smp_label($slot), $cards[$id]];
foreach ($cards as $id => $c) if (!isset($usedIds[$id])) $hotelRows[] = ['未對應', $c];
$hotelPages = $hotelRows ? array_merge([array_slice($hotelRows, 0, 26)], array_chunk(array_slice($hotelRows, 26), 80)) : [[]];
$total = $optGuests ? count($mapPages) + count($unPages) : count($hotelPages);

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
function smp_meta(array $c, array $o): string {
    $m = [];
    if ($o['count']) $m[] = (int)$c['filled'] . '/' . (int)$c['capacity'] . ' 位';
    if ($o['veg'] && (int)$c['veg'] > 0) $m[] = '素' . (int)$c['veg'];
    if ($o['baby'] && (int)$c['babyCount'] > 0) $m[] = '嬰' . (int)$c['babyCount'];
    return implode(' · ', $m);
}
function smp_map(array $slotTable, array $cards, array $hlSlots, array $o = ['name' => true, 'count' => false, 'veg' => false, 'baby' => false], bool $big = false): string {
    $out = '<div class="vmap' . ($big ? ' vmap-big' : '') . '"><div class="v-stage">舞　台</div><div class="v-service">備餐區</div><div class="v-aisle"><span>進場走道</span></div><div class="v-door">入口</div>';
    for ($slot = 1; $slot <= 22; $slot++) {
        [$x, $y] = smp_pos($slot);
        $id = $slotTable[$slot] ?? null;
        $cls = 'vt' . ($id === null ? ' vt-empty' : '') . (in_array($slot, $hlSlots, true) ? ' vt-hl' : ($hlSlots ? ' vt-dim' : ''));
        $sub = $id === null ? '未對應' : ($o['name'] ? (string)$cards[$id]['name'] : '');
        $meta = $id !== null ? smp_meta($cards[$id], $o) : '';
        $out .= '<div class="' . $cls . '" style="left:' . $x . '%;top:' . $y . '%"><b>' . sp_h(smp_label($slot)) . '</b>'
              . ($sub !== '' ? '<small>' . sp_h($sub) . '</small>' : '') . ($meta !== '' ? '<em>' . sp_h($meta) . '</em>' : '') . '</div>';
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
.vt em { font-style: normal; font-size: 6.5pt; color: #5E5448; white-space: nowrap; }
.vt-hl em { color: #fff; }
.vmap-big { height: 128mm; }
.vmap-big .vt { height: 11.5%; width: 18.5%; }
.vmap-big .vt b { font-size: 10pt; }
.vmap-big .vt small { font-size: 7.5pt; color: #3D362E; }
.vmap-big .vt em { font-size: 7pt; }
.htables { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 5mm; align-items: start; }
.htable { width: 100%; border-collapse: collapse; font-size: 9.5pt; table-layout: fixed; }
.htable th, .htable td { border-bottom: 0.3mm solid #E6DCC8; padding: 1mm 1.5mm; text-align: center; overflow-wrap: anywhere; }
.htable th { background: #F4EDDF; font-weight: 600; font-size: 9pt; }
.htable th:first-child, .htable td:first-child { width: 15mm; white-space: nowrap; }
.htable .l { text-align: left; }
.htotal { margin-top: auto; text-align: right; font-size: 11pt; font-weight: 600; border-top: 0.45mm solid #9C7F52; padding-top: 2.5mm; }
.ctag { display: inline-block; margin-right: 1.5mm; padding: 0.2mm 1.6mm; border-radius: 2mm; background: #F3E9D4; color: #7A6340; font-size: 9pt; }
</style>
</head>
<body>
<div class="sp-bar"><button type="button" onclick="window.print()">列印／另存 PDF</button><button type="button" class="ghost" onclick="window.close()">關閉</button></div>
<?php $opts = ['name' => $optName, 'count' => $optCount, 'veg' => $optVeg, 'baby' => $optBaby]; ?>
<?php if (!$optGuests): ?>
<?php $sumFilled = 0; $sumVeg = 0; $sumBaby = 0; foreach ($hotelRows as [, $c]) { $sumFilled += (int)$c['filled']; $sumVeg += (int)$c['veg']; $sumBaby += (int)$c['babyCount']; } ?>
<?php foreach ($hotelPages as $i => $rowsOnPage): ?>
<section class="sheet">
  <?= sp_header($title . '　場地桌次配置', trim($date . '　' . $venue), $now, $i + 1, $total) ?>
  <?php if ($i === 0): ?><?= smp_map($slotTable, $cards, [], $opts, true) ?><?php endif; ?>
  <?php if ($rowsOnPage): ?>
  <div class="htables">
  <?php foreach (array_chunk($rowsOnPage, (int)ceil(count($rowsOnPage) / 2)) as $half): ?>
    <table class="htable"><thead><tr><th>桌號</th><?php if ($optName): ?><th class="l">桌名</th><?php endif; ?><?php if ($optCount): ?><th>人數</th><?php endif; ?><?php if ($optVeg): ?><th>素食</th><?php endif; ?><?php if ($optBaby): ?><th>嬰兒椅</th><?php endif; ?></tr></thead><tbody>
    <?php foreach ($half as [$lab, $c]): ?>
      <tr><td><?= sp_h($lab) ?></td><?php if ($optName): ?><td class="l"><?= sp_h((string)$c['name']) ?></td><?php endif; ?><?php if ($optCount): ?><td><?= (int)$c['filled'] ?>／<?= (int)$c['capacity'] ?></td><?php endif; ?><?php if ($optVeg): ?><td><?= (int)$c['veg'] ?: '—' ?></td><?php endif; ?><?php if ($optBaby): ?><td><?= (int)$c['babyCount'] ?: '—' ?></td><?php endif; ?></tr>
    <?php endforeach; ?>
    </tbody></table>
  <?php endforeach; ?>
  </div>
  <?php else: ?><div class="empty">尚未設定任何桌次。</div><?php endif; ?>
  <?php if ($i === count($hotelPages) - 1): ?>
  <div class="htotal">合計　<?= count($hotelRows) ?> 桌<?php if ($optCount): ?>　｜　人數 <?= $sumFilled ?> 位<?php endif; ?><?php if ($optVeg): ?>　｜　素食 <?= $sumVeg ?> 位<?php endif; ?><?php if ($optBaby): ?>　｜　嬰兒座椅 <?= $sumBaby ?> 張<?php endif; ?></div>
  <?php endif; ?>
</section>
<?php endforeach; ?>
<?php else: ?>
<?php foreach ($mapPages as $i => $pg): ?>
<?php $hl = $pg['mapped'] ? array_map(static fn($it) => $it[0], $pg['items']) : []; ?>
<section class="sheet">
  <?= sp_header($title . '　場地圖桌次', trim($date . '　' . $venue), $now, $i + 1, $total,
        $pg['mapped'] ? ($hl ? '本頁：' . implode('、', array_map('smp_label', $hl)) : '') : '本頁：未放上場地圖的桌次') ?>
  <?= smp_map($slotTable, $cards, $hl, ['name' => $optName, 'count' => false, 'veg' => false, 'baby' => false]) ?>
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
      <div class="card-top"><div class="card-name"><?php if ($slot !== null): ?><span class="no"><?= sp_h(smp_badge($slot)) ?></span><?= sp_h(smp_label($slot)) ?><?php endif; ?><?php if ($optName && ($slot === null || preg_replace('/\s+/u', '', (string)$c['name']) !== preg_replace('/\s+/u', '', smp_label($slot)))): ?><?= $slot !== null ? '　' : '' ?><?= sp_h($c['name']) ?><?php endif; ?></div><div class="card-cnt"><?php if ($optVeg && (int)$c['veg'] > 0): ?><span class="ctag">素 <?= (int)$c['veg'] ?></span><?php endif; ?><?php if ($optBaby && (int)$c['babyCount'] > 0): ?><span class="ctag">嬰 <?= (int)$c['babyCount'] ?></span><?php endif; ?><?php if ($optCount): ?><?= (int)$c['filled'] ?>／<?= (int)$c['capacity'] ?> 位<?php endif; ?></div></div>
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
      <div class="note">備註：<?php if ($optBaby && $c['baby']): ?>嬰兒座椅 <?= (int)$c['baby'][0] ?> 張（<?= sp_h(implode('、', $c['baby'][1])) ?>）<?php endif; ?></div>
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
<?php endif; ?>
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
