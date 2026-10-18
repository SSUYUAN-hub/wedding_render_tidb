<?php
// 第 4b 批（2026-10-18）：回傳內容不變，另附比對憑證；拒絕其他網站發起的請求
require_once __DIR__ . '/../includes/rsvp_ticket.php';
require_once __DIR__ . '/../includes/rate_limit.php';
header('Content-Type: application/json; charset=utf-8');
if (!rsvp_same_origin(false)) rsvp_reload('頁面已過期，請重新整理後再填寫');
// 限速（第 4c 批）L7：同一 IP 10 分鐘查姓名 200 次
try { $rl = rl_hit('rsvp_match_ip', rl_client_ip(), 200, 600); } catch (RateLimitUnavailable $e) { rl_json_503($e); }
if (!$rl['ok']) rl_json_429($rl['retry'], '操作太頻繁，請稍後再試');

$wid  = 1;
$db   = getDB();
$name = trim($_GET['name'] ?? '');

if (!$name) {
    echo json_encode(['ok' => true, 'data' => []]);
    exit;
}

$stmt = $db->prepare("SELECT g.id, g.relation_type_id, w2.types AS leaf_label, w1.types AS parent_label
    FROM guests g
    LEFT JOIN whos w2 ON w2.id = g.relation_type_id
    LEFT JOIN whos w1 ON w1.id = w2.main_id
    WHERE g.wedding_id = ? AND g.name = ? AND g.rsvp_status = 'pending' AND g.not_in_list = 0");
$stmt->execute([$wid, $name]);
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
