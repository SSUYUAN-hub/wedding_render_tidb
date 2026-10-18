<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/push_config.php';
requireLogin();
requirePermissionApi('seats');
$db = getDB();

verifyCsrf();
$body   = json_decode(file_get_contents('php://input'), true) ?? [];
$action = $body['action'] ?? '';

// 推播停用時不接受新訂閱（取消訂閱、查詢狀態仍可使用）
if ($action === 'subscribe' && !wp_push_enabled()) jsonErr('推播功能目前未啟用', 409);

if ($action === 'subscribe') {
    $sub = $body['subscription'] ?? [];
    $endpoint = $sub['endpoint'] ?? '';
    $p256dh   = $sub['keys']['p256dh'] ?? '';
    $auth     = $sub['keys']['auth'] ?? '';
    if (!$endpoint || !$p256dh || !$auth) jsonErr('訂閱資料不完整');

    $userId = (int)($_SESSION['user_id'] ?? 0);
    $endpointHash = hash('sha256', $endpoint);

    $stmt = $db->prepare("
        INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, p256dh, auth)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE endpoint = VALUES(endpoint), p256dh = VALUES(p256dh), auth = VALUES(auth)
    ");
    $stmt->execute([$userId, $endpoint, $endpointHash, $p256dh, $auth]);
    jsonOk();
}

if ($action === 'unsubscribe') {
    $endpoint = $body['endpoint'] ?? '';
    if (!$endpoint) jsonErr('缺少 endpoint');
    $userId = (int)($_SESSION['user_id'] ?? 0);
    $endpointHash = hash('sha256', $endpoint);
    $db->prepare("DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?")
       ->execute([$userId, $endpointHash]);
    jsonOk();
}

if ($action === 'status') {
    $userId = (int)($_SESSION['user_id'] ?? 0);
    $stmt = $db->prepare("SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ?");
    $stmt->execute([$userId]);
    jsonOk(['subscribed' => (int)$stmt->fetchColumn() > 0]);
}

jsonErr('未知操作');
