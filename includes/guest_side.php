<?php
// G3（2026-10-23）：判斷賓客屬於男方或女方的共用查詢條件（RSVP 統計與名單共用）。
// 規則與 G2 禮金登記（api/gift.php 的 gift_guest_side）相同：
//   - 有分類：第一層（跟誰有關）名稱含「男方」就算男方，含「女方」就算女方；兩者都含則不計
//     （分類本身就是第一層時，用它自己的名稱）
//   - 沒有分類：只有關係文字剛好是「男方親友」／「女方親友」才計入（由禮金登記新增的賓客）
//   - 其他（未分類、共同友人等）兩邊都不算
// 使用方式：FROM guests g 之後接 guest_side_join()，WHERE 加上 guest_side_cond('男方')。

function guest_side_join(): string {
    return " LEFT JOIN whos gs_leaf ON gs_leaf.id = g.relation_type_id
             LEFT JOIN whos gs_top  ON gs_top.id = gs_leaf.main_id ";
}

function guest_side_cond(string $side): string {
    if (!in_array($side, ['男方', '女方'], true)) throw new InvalidArgumentException('guest_side_cond');
    $other = $side === '男方' ? '女方' : '男方';
    $top = "(CASE WHEN gs_leaf.main_id = 0 THEN gs_leaf.types ELSE gs_top.types END)";
    return "((g.relation_type_id IS NOT NULL AND gs_leaf.id IS NOT NULL
              AND $top LIKE '%{$side}%' AND $top NOT LIKE '%{$other}%')
             OR (g.relation_type_id IS NULL AND g.relation = '{$side}親友'))";
}
