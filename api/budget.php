<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermissionApi('budget');
$db  = getDB();
$wid = currentWeddingId();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $db->prepare("SELECT * FROM budget_items WHERE wedding_id=? ORDER BY id ASC");
    $stmt->execute([$wid]);
    jsonOk($stmt->fetchAll());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = $body['action'] ?? '';
    $colors = ['#9C7F52','#1D9E75','#EF9F27','#D4537E','#378ADD','#8A7D6A','#E24B4A','#BA7517'];

    if ($action === 'create') {
        $cat = trim($body['category'] ?? '');
        if (!$cat) jsonErr('類別不得為空');
        // 隨機顏色
        $cnt = $db->prepare("SELECT COUNT(*) FROM budget_items WHERE wedding_id=?");
        $cnt->execute([$wid]);
        $color = $colors[$cnt->fetchColumn() % count($colors)];
        $stmt = $db->prepare("INSERT INTO budget_items (wedding_id, category, total_amount, paid_amount, vendor, note, color) VALUES (?,?,?,?,?,?,?)");
        $stmt->execute([$wid, $cat, (int)($body['total_amount']??0), (int)($body['paid_amount']??0), $body['vendor']??'', $body['note']??'', $color]);
        jsonOk(['id' => $db->lastInsertId()]);
    }
    if ($action === 'update') {
        requireEditApi();
        $id  = (int)($body['id'] ?? 0);
        $cat = trim($body['category'] ?? '');
        if (!$id || !$cat) jsonErr('資料不完整');
        $stmt = $db->prepare("UPDATE budget_items SET category=?, total_amount=?, paid_amount=?, vendor=?, note=? WHERE id=? AND wedding_id=?");
        $stmt->execute([$cat, (int)($body['total_amount']??0), (int)($body['paid_amount']??0), $body['vendor']??'', $body['note']??'', $id, $wid]);
        jsonOk();
    }
    if ($action === 'delete') {
        requireEditApi();
        $id = (int)($body['id'] ?? 0);
        if (!$id) jsonErr('缺少 ID');
        $stmt = $db->prepare("DELETE FROM budget_items WHERE id=? AND wedding_id=?");
        $stmt->execute([$id, $wid]);
        jsonOk();
    }
    if ($action === 'bulk_delete') {
        requireEditApi();
        $ids = sanitizeIdList($body['ids'] ?? []);
        if (!$ids) jsonErr('沒有選取任何項目');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("DELETE FROM budget_items WHERE wedding_id=? AND id IN ($placeholders)");
        $stmt->execute([$wid, ...$ids]);
        jsonOk(['deleted' => $stmt->rowCount()]);
    }
    if ($action === 'update_total') {
        requireEditApi();
        $total = (int)($body['total_budget'] ?? -1);
        if ($total < 0) jsonErr('請輸入有效的總預算金額');
        $stmt = $db->prepare("UPDATE weddings SET total_budget=? WHERE id=?");
        $stmt->execute([$total, $wid]);
        jsonOk();
    }
    jsonErr('未知操作');
}
