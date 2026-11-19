<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requireAdminApi();
$db = getDB();

const MODULES = ['guests', 'rsvp', 'seats', 'checkin', 'gift', 'cakes', 'budget', 'account', 'edit'];

// GET：查詢所有組別
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rows = $db->query("SELECT * FROM `groups` ORDER BY is_locked DESC, id ASC")->fetchAll();
    foreach ($rows as &$r) {
        $r['permissions'] = json_decode($r['permissions'], true) ?: [];
    }
    unset($r);
    jsonOk($rows);
}

// POST：新增 / 改名 / 調整權限 / 刪除
verifyCsrf();
$body   = json_decode(file_get_contents('php://input'), true) ?? [];
$action = $body['action'] ?? '';

if ($action === 'create') {
    $name = trim($body['name'] ?? '');
    if (!$name) jsonErr('請輸入組別名稱');

    $perms = array_fill_keys(MODULES, 0);
    $db->prepare("INSERT INTO `groups` (name, is_locked, permissions) VALUES (?, 0, ?)")
       ->execute([$name, json_encode($perms, JSON_UNESCAPED_UNICODE)]);

    jsonOk(['id' => $db->lastInsertId()]);
}

if ($action === 'rename') {
    $id   = (int)($body['id'] ?? 0);
    $name = trim($body['name'] ?? '');
    if (!$name) jsonErr('組別名稱不能是空白');

    $stmt = $db->prepare("SELECT is_locked FROM `groups` WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) jsonErr('找不到這個組別', 404);
    if ($row['is_locked']) jsonErr('最高權限組別無法改名');

    $db->prepare("UPDATE `groups` SET name = ? WHERE id = ?")->execute([$name, $id]);
    jsonOk();
}

if ($action === 'toggle_permission') {
    $id      = (int)($body['id'] ?? 0);
    $module  = $body['module'] ?? '';
    $allowed = !empty($body['allowed']) ? 1 : 0;

    if (!in_array($module, MODULES, true)) jsonErr('未知的功能項目');

    $stmt = $db->prepare("SELECT * FROM `groups` WHERE id = ?");
    $stmt->execute([$id]);
    $group = $stmt->fetch();
    if (!$group) jsonErr('找不到這個組別', 404);
    if ($group['is_locked']) jsonErr('最高權限組別的權限無法調整');
    if ($module === 'account') jsonErr('帳號管理僅限最高權限組別使用');

    $perms = json_decode($group['permissions'], true) ?: [];
    $perms[$module] = $allowed;
    $db->prepare("UPDATE `groups` SET permissions = ? WHERE id = ?")
       ->execute([json_encode($perms, JSON_UNESCAPED_UNICODE), $id]);
    jsonOk();
}

if ($action === 'delete') {
    $id = (int)($body['id'] ?? 0);

    $stmt = $db->prepare("SELECT is_locked FROM `groups` WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) jsonErr('找不到這個組別', 404);
    if ($row['is_locked']) jsonErr('最高權限組別無法刪除');

    $chk = $db->prepare("SELECT COUNT(*) FROM users WHERE group_id = ?");
    $chk->execute([$id]);
    if ($chk->fetchColumn() > 0) {
        jsonErr('這個組別目前還有帳號使用中，請先把這些帳號改到其他組別再刪除');
    }

    $db->prepare("DELETE FROM `groups` WHERE id = ?")->execute([$id]);
    jsonOk();
}

jsonErr('未知的操作');
