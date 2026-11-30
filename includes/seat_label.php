<?php
// G33（2026-11-30）：報到／喜餅畫面的桌次顯示。
// 主桌人數（head_table_count）與一般桌（table_id）分開判斷：全部人數在主桌時顯示「主桌」而非待分配；
// 一般桌優先顯示飯店桌號（依場地圖對應，例如「5 桌」），未對應場地圖時顯示系統桌名。
// seat_pending＝仍有人數（出席－主桌）沒有一般桌，與座位安排「待分配」判斷相同。
function seat_label_lookup(PDO $db, int $wid): array {
    $slots = [];
    try {
        $st = $db->prepare('SELECT mapping_json FROM seating_floorplans WHERE wedding_id=?');
        $st->execute([$wid]);
        $map = json_decode((string)($st->fetchColumn() ?: '{}'), true);
        if (is_array($map)) {
            for ($slot = 2; $slot <= 22; $slot++) {
                $tid = (int)($map[(string)$slot] ?? 0);
                if ($tid > 0 && !isset($slots[$tid])) $slots[$tid] = $slot;
            }
        }
    } catch (PDOException $e) { $slots = []; }   // 場地圖表不存在時退回系統桌名
    return $slots;
}
function seat_label_apply(array $row, array $slots): array {
    $head = (int)($row['head_table_count'] ?? 0);
    $seatable = (int)($row['headcount'] ?? 0) - $head;
    $tid = (int)($row['table_id'] ?? 0);
    $parts = [];
    if ($head > 0) $parts[] = '主桌';
    if ($tid > 0 && $seatable > 0) {
        $slot = $slots[$tid] ?? null;
        $parts[] = $slot !== null ? ($slot === 22 ? '備桌' : $slot . ' 桌') : (string)($row['table_name'] ?? '');
    }
    $row['seat_label'] = $parts ? implode('＋', array_filter($parts, 'strlen')) : null;
    $row['seat_pending'] = ($seatable > 0 && $tid <= 0);
    return $row;
}
