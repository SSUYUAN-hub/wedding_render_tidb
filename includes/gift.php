<?php
// G38（2026-12-07）：禮金共用函式（自 api/gift.php 移出，內容不變），供禮金 API 與禮金明細輸出（pages/gift_print.php）使用。
require_once __DIR__ . '/admin_lists.php';

// ===== G2（2026-10-21）：禮金登記依男方／女方搜尋賓客、帶出詳細關係 =====
// 判斷哪一方：賓客分類的第一層（跟誰有關）名稱含「男方」或「女方」（不能兩者都含）；
// 沒有分類時，只認由禮金登記新增時存下的精確文字「男方親友」／「女方親友」。
const GIFT_SIDES = ['男方', '女方'];

// 共用查詢：賓客＋第一層與第二層分類名稱（只取禮金登記需要的欄位，不含電話、報到碼）
function gift_guest_sql(string $extraWhere): string {
    return "SELECT g.id, g.name, g.rsvp_name, g.relation, g.relation_type_id, g.rsvp_status, g.not_in_list,
                   leaf.types AS leaf_types, leaf.main_id AS leaf_main, top.types AS top_types
            FROM guests g
            LEFT JOIN whos leaf ON leaf.id = g.relation_type_id
            LEFT JOIN whos top  ON top.id = leaf.main_id
            WHERE g.wedding_id = ? $extraWhere";
}

// 這位賓客屬於哪一方（男方／女方／null）與詳細關係文字
function gift_guest_side(array $g): array {
    if (!empty($g['relation_type_id']) && $g['leaf_types'] !== null) {
        $topName = ((int)$g['leaf_main'] === 0) ? (string)$g['leaf_types'] : (string)($g['top_types'] ?? '');
        $hasM = str_contains($topName, '男方'); $hasF = str_contains($topName, '女方');
        $side = ($hasM xor $hasF) ? ($hasM ? '男方' : '女方') : null;
        $detail = ((int)$g['leaf_main'] === 0) ? (string)$g['leaf_types'] : ($topName . '的' . $g['leaf_types']);
        return [$side, $detail];
    }
    if (empty($g['relation_type_id'])) {
        if ($g['relation'] === '男方親友') return ['男方', '男方親友'];
        if ($g['relation'] === '女方親友') return ['女方', '女方親友'];
    }
    return [null, (string)($g['relation'] ?? '')];
}

// 某一方的候選（$q 空白＝全部；$exact＝姓名或表單填寫姓名完全相同）
function gift_side_guests(PDO $db, int $wid, string $side, string $q, bool $exact, int $limit): array {
    if ($exact) {
        $st = $db->prepare(gift_guest_sql("AND (g.name = ? OR g.rsvp_name = ?)") . " ORDER BY g.name, g.id");
        $st->execute([$wid, $q, $q]);
    } elseif ($q !== '') {
        $st = $db->prepare(gift_guest_sql("AND (g.name LIKE ? OR g.rsvp_name LIKE ?)") . " ORDER BY g.name, g.id");
        $st->execute([$wid, "%$q%", "%$q%"]);
    } else {
        $st = $db->prepare(gift_guest_sql("") . " ORDER BY g.name, g.id");
        $st->execute([$wid]);
    }
    $out = [];
    foreach ($st->fetchAll() as $g) {
        [$sd, $detail] = gift_guest_side($g);
        if ($sd !== $side) continue;
        $out[] = ['id' => (int)$g['id'], 'name' => $g['name'], 'rsvp_name' => $g['rsvp_name'], 'relation' => $detail,
                  'rsvp_status' => $g['rsvp_status'], 'not_in_list' => (int)$g['not_in_list']];
        if (count($out) >= $limit) break;
    }
    return $out;
}

// 全部禮金紀錄：關係改為連結賓客目前的詳細關係；_side／_relation 為分類篩選用，gift_side 為男方／女方（無法判斷為空字串）
function gift_summary_rows(PDO $db, int $wid): array {
    $st = $db->prepare("SELECT r.*, g.id AS linked_guest_id, g.relation_type_id, g.relation AS guest_relation,
        leaf.types AS leaf_types, leaf.main_id AS leaf_main, top.types AS top_types
        FROM gift_records r LEFT JOIN guests g ON g.id=r.guest_id AND g.wedding_id=r.wedding_id
        LEFT JOIN whos leaf ON leaf.id=g.relation_type_id LEFT JOIN whos top ON top.id=leaf.main_id
        WHERE r.wedding_id=? ORDER BY r.recorded_at DESC, r.id DESC");
    $st->execute([$wid]); $rows=[];
    foreach ($st->fetchAll() as $r) {
        [$r['_side'],$r['_relation']] = admin_list_classify($r);
        if ($r['linked_guest_id'] !== null) {
            [, $detail] = gift_guest_side(['relation_type_id'=>$r['relation_type_id'], 'relation'=>$r['guest_relation'],
                'leaf_types'=>$r['leaf_types'], 'leaf_main'=>$r['leaf_main'], 'top_types'=>$r['top_types']]);
            if ($detail !== '') $r['relation']=$detail;
        }
        // G11-3：編輯視窗預選男方／女方（判斷規則同新增）
        [$gs] = $r['linked_guest_id'] !== null
            ? gift_guest_side(['relation_type_id'=>$r['relation_type_id'], 'relation'=>$r['guest_relation'],
                'leaf_types'=>$r['leaf_types'], 'leaf_main'=>$r['leaf_main'], 'top_types'=>$r['top_types']])
            : gift_guest_side(['relation_type_id'=>null, 'relation'=>$r['relation']]);
        $r['gift_side'] = $gs ?? '';
        unset($r['linked_guest_id'],$r['guest_relation'],$r['leaf_types'],$r['leaf_main'],$r['top_types']);
        $rows[]=$r;
    }
    return $rows;
}
