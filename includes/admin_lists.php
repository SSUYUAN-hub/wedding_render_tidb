<?php
// Shared, read-only list filtering. No guest or gift identities are changed here.
function admin_list_options(PDO $db): array {
    $rows = $db->query('SELECT id, main_id, types FROM whos ORDER BY sort_order, id')->fetchAll();
    $tops = [];
    foreach ($rows as $row) if ((int)$row['main_id'] === 0) {
        $tops[(int)$row['id']] = ['id'=>(string)$row['id'], 'label'=>$row['types'], 'children'=>[]];
    }
    foreach ($rows as $row) if (isset($tops[(int)$row['main_id']])) {
        $tops[(int)$row['main_id']]['children'][] = ['id'=>(string)$row['id'], 'label'=>$row['types']];
    }
    $tops['unclassified'] = ['id'=>'unclassified', 'label'=>'未分類', 'children'=>[]];
    return array_values($tops);
}

function admin_list_input(array $options, bool $gift): array {
    $out = [];
    foreach (['q','side','relation','method','status'] as $key) {
        if (isset($_GET[$key]) && !is_string($_GET[$key])) jsonErr('篩選條件格式不正確');
        $out[$key] = trim((string)($_GET[$key] ?? ''));
    }
    if (mb_strlen($out['q']) > 100) jsonErr('搜尋文字太長');
    if (!in_array($out['method'], ['', 'cash','envelope','transfer','other'], true)
        || !in_array($out['status'], ['', 'checked','unchecked'], true)) jsonErr('篩選條件不正確');
    if ($gift && $out['status'] !== '') jsonErr('不適用的報到條件');
    if (!$gift && $out['method'] !== '') jsonErr('不適用的禮金方式');
    $top = null;
    foreach ($options as $option) if ($option['id'] === $out['side']) $top = $option;
    if ($out['side'] !== '' && !$top) jsonErr('找不到關係分類');
    if ($out['relation'] !== '' && (!$top || !in_array($out['relation'], array_column($top['children'],'id'), true))) {
        jsonErr('請重新選擇關係類別');
    }
    return $out;
}

function admin_list_classify(array $row): array {
    if ($row['leaf_types'] === null || $row['leaf_types'] === '') return ['unclassified',''];
    if ((int)$row['leaf_main'] === 0) return [(string)$row['relation_type_id'],''];
    if ($row['top_types'] === null) return ['unclassified',''];
    return [(string)$row['leaf_main'], (string)$row['relation_type_id']];
}

function admin_list_matches(array $row, array $filter): bool {
    $name = (string)($row['guest_name'] ?? $row['name'] ?? '');
    $rsvp = (string)($row['rsvp_name'] ?? '');
    if ($filter['q'] !== '' && mb_stripos($name,$filter['q']) === false && mb_stripos($rsvp,$filter['q']) === false) return false;
    if ($filter['side'] !== '' && $row['_side'] !== $filter['side']) return false;
    if ($filter['relation'] !== '' && $row['_relation'] !== $filter['relation']) return false;
    return $filter['method'] === '' || ($row['method'] ?? '') === $filter['method'];
}

function admin_gift_stats(array $rows): array {
    $amounts = array_map(static fn($r)=>(int)$r['amount'], $rows);
    $count = count($amounts); $sum = array_sum($amounts);
    return ['total'=>$sum, 'count'=>$count, 'average'=>$count ? (int)round($sum/$count) : 0, 'max'=>$count ? max($amounts) : 0];
}

// G39（2026-12-07）：婉拒且未報到的賓客不計入應到人數（未到、報到率）；婉拒後仍到場報到者照常計入
function admin_checkin_expected(array $r): bool {
    return (int)$r['checked_in'] === 1 || ($r['rsvp_status'] ?? '') !== 'declined';
}

function admin_checkin_stats(array $rows): array {
    $rows = array_values(array_filter($rows, 'admin_checkin_expected'));
    $total = count($rows);
    $checked = count(array_filter($rows, static fn($r)=>(int)$r['checked_in'] === 1));
    return ['total'=>$total, 'checked'=>$checked, 'absent'=>$total-$checked, 'rate'=>$total ? (int)round($checked/$total*100) : 0];
}
