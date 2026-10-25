<?php
// 第 4b 批（2026-10-18）：回傳內容不變，另附比對憑證；拒絕其他網站發起的請求
// 2026-10-19：改只收 POST（電話放本文）；先擋已填寫、再對應姓名＋電話精確相符者，最後才是原本的姓名比對（rsvp_resolve）
require_once __DIR__ . '/../includes/rsvp_ticket.php';
require_once __DIR__ . '/../includes/rsvp_gate.php';
require_once __DIR__ . '/../includes/rate_limit.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['ok' => false, 'error' => '無效請求'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!rsvp_same_origin(true)) rsvp_reload('頁面已過期，請重新整理後再填寫');
// 限速（第 4c 批）L7：同一 IP 10 分鐘查姓名 200 次
try { $rl = rl_hit('rsvp_match_ip', rl_client_ip(), 200, 600); } catch (RateLimitUnavailable $e) { rl_json_503($e); }
if (!$rl['ok']) rl_json_429($rl['retry'], '操作太頻繁，請稍後再試');

$wid  = 1;
$db   = getDB();
rsvp_require_open($db, $wid);
$rawName  = $_POST['name']  ?? '';
$rawPhone = $_POST['phone'] ?? '';
if (!is_string($rawName) || !is_string($rawPhone)) {
    echo json_encode(['ok' => false, 'error' => '資料格式不正確，請重新整理後再填寫'], JSON_UNESCAPED_UNICODE);
    exit;
}
$name  = trim($rawName);
$phone = trim($rawPhone);

if (!$name) {
    echo json_encode(['ok' => true, 'data' => []]);
    exit;
}
if (!preg_match('/^09\d{8}$/', $phone)) {
    echo json_encode(['ok' => false, 'error' => RSVP_PHONE_MSG], JSON_UNESCAPED_UNICODE);
    exit;
}

// 第 1、2 步：已填寫／姓名＋電話精確對應（不回傳任何電話）
$res = rsvp_resolve($db, $wid, $name, $phone);
if ($res['type'] === 'already')   { echo json_encode(['ok' => false, 'error' => RSVP_ALREADY_MSG], JSON_UNESCAPED_UNICODE); exit; }
if ($res['type'] === 'dup_exact') { echo json_encode(['ok' => false, 'error' => RSVP_DUP_MSG], JSON_UNESCAPED_UNICODE); exit; }
$exactId = $res['type'] === 'exact' ? $res['id'] : 0;

$stmt = $db->prepare("SELECT g.id, g.relation_type_id, w2.types AS leaf_label, w1.types AS parent_label
    FROM guests g
    LEFT JOIN whos w2 ON w2.id = g.relation_type_id
    LEFT JOIN whos w1 ON w1.id = w2.main_id
    WHERE g.wedding_id = ? AND g.name = ? AND g.rsvp_status = 'pending' AND g.not_in_list = 0"
    . ($exactId ? " AND g.id = ?" : ''));
$stmt->execute($exactId ? [$wid, $name, $exactId] : [$wid, $name]);   // 精確對應時只回傳這 1 筆（前端走原本 1 筆自動對應）
$rows = $stmt->fetchAll();

$data = array_map(function ($r) {
    $label = '';
    if ($r['parent_label'] && $r['leaf_label']) {
        $label = $r['parent_label'] . '的' . $r['leaf_label'];
    } elseif ($r['leaf_label']) {
        $label = $r['leaf_label'];
    }
    return ['id' => (int)$r['id'], 'relation_label' => $label];
}, $rows);

$out = ['ok' => true, 'data' => $data];
if ($data) $out['ticket'] = rsvp_ticket_issue($wid, $name, array_column($data, 'id'));
echo json_encode($out);
