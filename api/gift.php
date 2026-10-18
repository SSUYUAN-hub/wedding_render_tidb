<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermissionApi('gift');
$db  = getDB();
$wid = currentWeddingId();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $q = '%'.trim($_GET['q'] ?? '').'%';
    $stmt = $db->prepare("SELECT * FROM gift_records WHERE wedding_id=? AND guest_name LIKE ? ORDER BY recorded_at DESC");
    $stmt->execute([$wid, $q]);
    jsonOk($stmt->fetchAll());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = $body['action'] ?? '';

    if ($action === 'create') {
        $name = trim($body['guest_name'] ?? '');
        $amt  = (int)($body['amount'] ?? 0);
        if (!$name || !$amt) jsonErr('資料不完整');
        $stmt = $db->prepare("INSERT INTO gift_records (wedding_id, guest_name, relation, amount, method, note) VALUES (?,?,?,?,?,?)");
        $stmt->execute([$wid, $name, $body['relation']??'', $amt, $body['method']??'cash', $body['note']??'']);
        jsonOk(['id' => $db->lastInsertId()]);
    }
    if ($action === 'delete') {
        requireEditApi();
        $id = (int)($body['id'] ?? 0);
        if (!$id) jsonErr('缺少 ID');
        $stmt = $db->prepare("DELETE FROM gift_records WHERE id=? AND wedding_id=?");
        $stmt->execute([$id, $wid]);
        jsonOk();
    }
    if ($action === 'bulk_delete') {
        requireEditApi();
        $ids = sanitizeIdList($body['ids'] ?? []);
        if (!$ids) jsonErr('沒有選取任何項目');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("DELETE FROM gift_records WHERE wedding_id=? AND id IN ($placeholders)");
        $stmt->execute([$wid, ...$ids]);
        jsonOk(['deleted' => $stmt->rowCount()]);
    }
    jsonErr('未知操作');
}
