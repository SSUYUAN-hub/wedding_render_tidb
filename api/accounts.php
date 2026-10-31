<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requireAdminApi();
$db = getDB();
$me = currentUser();

// GET：查詢列表 / 查詢單一帳號 / 查詢待審核清單
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['pending'])) {
        $rows = $db->query("SELECT id, name, account, email, phone, created_at
            FROM users WHERE status = 'pending' ORDER BY created_at ASC")->fetchAll();
        jsonOk($rows);
    }

    if (isset($_GET['id'])) {
        $id = (int)$_GET['id'];
        $stmt = $db->prepare("SELECT id, account, name, title, group_id FROM users WHERE id = ? AND status = 'active'");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) jsonErr('找不到這個帳號', 404);
        jsonOk($row);
    }

    $rows = $db->query("SELECT u.id, u.account, u.name, u.title, u.group_id, g.name AS group_name, g.is_locked
        FROM users u LEFT JOIN `groups` g ON g.id = u.group_id
        WHERE u.status = 'active'
        ORDER BY g.is_locked DESC, u.id ASC")->fetchAll();
    jsonOk($rows);
}

// POST：新增 / 更新 / 刪除
verifyCsrf();
$body   = json_decode(file_get_contents('php://input'), true) ?? [];
$action = $body['action'] ?? '';

if ($action === 'create') {
    $account  = trim($body['account']  ?? '');
    $password = $body['password'] ?? '';
    $name     = trim($body['name']     ?? '');
    $title    = trim($body['title']    ?? '');
    $groupId  = (int)($body['group_id'] ?? 0);

    if (!$account || !$password || !$name || !$groupId) {
        jsonErr('請填寫完整的帳號資訊');
    }
    if (strlen($password) < 8) {
        jsonErr('密碼至少需要 8 個字元');
    }

    $gchk = $db->prepare("SELECT COUNT(*) FROM `groups` WHERE id = ?");
    $gchk->execute([$groupId]);
    if ($gchk->fetchColumn() == 0) jsonErr('找不到這個組別', 404);

    $chk = $db->prepare("SELECT COUNT(*) FROM users WHERE account = ?");
    $chk->execute([$account]);
    if ($chk->fetchColumn() > 0) jsonErr('這個帳號名稱已經有人使用了');

    $hash = password_hash($password, PASSWORD_DEFAULT);
    // email 欄位保留給「找回密碼」使用，這裡先用帳號自動產生一個佔位信箱，之後可以請當事人自行更新成真實信箱
    $placeholderEmail = $account . '@wedding.local';

    $db->prepare("INSERT INTO users (account, password, name, title, group_id, email, role)
        VALUES (?, ?, ?, ?, ?, ?, 'staff')")
       ->execute([$account, $hash, $name, $title, $groupId, $placeholderEmail]);

    jsonOk(['id' => $db->lastInsertId()]);
}

if ($action === 'update') {
    $id       = (int)($body['id'] ?? 0);
    $name     = trim($body['name']  ?? '');
    $title    = trim($body['title'] ?? '');
    $groupId  = (int)($body['group_id'] ?? 0);
    $password = $body['password'] ?? '';
    $newAccount = array_key_exists('account', $body) ? trim((string)$body['account']) : null;

    if (!$id || !$name || !$groupId) jsonErr('請填寫完整的帳號資訊');

    // G11-1：最高權限可修改登入帳號；預設管理帳號 admin 不能修改。
    // 系統產生的佔位信箱（舊帳號@wedding.local）同步改成新帳號，首次設定判斷不變；使用者自己的信箱不動。
    $accSet = null;
    if ($newAccount !== null) {
        $cur = $db->prepare("SELECT account, email FROM users WHERE id = ? AND status = 'active'");
        $cur->execute([$id]);
        $curRow = $cur->fetch();
        if (!$curRow) jsonErr('找不到這個帳號', 404);
        if ($newAccount !== $curRow['account']) {
            if (strtolower($curRow['account']) === 'admin') jsonErr('預設管理帳號 admin 不能修改');
            if ($newAccount === '') jsonErr('請輸入帳號');
            if (mb_strlen($newAccount) > 50) jsonErr('帳號最多 50 個字');
            $dup = $db->prepare("SELECT COUNT(*) FROM users WHERE account = ? AND id <> ?");
            $dup->execute([$newAccount, $id]);
            if ($dup->fetchColumn() > 0) jsonErr('這個帳號名稱已經有人使用了');
            $newEmail = null;
            if (strtolower((string)$curRow['email']) === strtolower($curRow['account'] . '@wedding.local')) {
                $newEmail = $newAccount . '@wedding.local';
                $edup = $db->prepare("SELECT COUNT(*) FROM users WHERE email = ? AND id <> ?");
                $edup->execute([$newEmail, $id]);
                if ($edup->fetchColumn() > 0) jsonErr('這個帳號名稱已經有人使用了');
            }
            $accSet = [$newAccount, $newEmail];
        }
    }

    if ($id === (int)$me['id'] && $groupId !== (int)$me['group_id']) {
        jsonErr('無法修改自己的組別，避免把自己鎖在系統外面');
    }

    $gchk = $db->prepare("SELECT COUNT(*) FROM `groups` WHERE id = ?");
    $gchk->execute([$groupId]);
    if ($gchk->fetchColumn() == 0) jsonErr('找不到這個組別', 404);

    if ($password !== '' && strlen($password) < 8) jsonErr('密碼至少需要 8 個字元');
    $hash = $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : null;
    $isSelf = $id === (int)$me['id'];

    // 改自己（第 4a 批）：交易內鎖定並確認登入仍有效，成功後保留目前登入；
    // 改他人：沿用原流程，對方的登入在下一次請求因指紋改變而失效。
    $self = null;
    if ($isSelf) {
        $db->beginTransaction();
        try {
            $self = wedding_lock_current_user($db);
            if ($self === null) {
                $db->rollBack();
                wedding_reject_login();
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
    if (!$isSelf && $accSet !== null) $db->beginTransaction(); // 帳號與其他欄位一起成功或一起不改
    try {
        if ($accSet !== null) {
            [$na, $ne] = $accSet;
            try {
                if ($ne !== null) {
                    $db->prepare("UPDATE users SET account=?, email=? WHERE id=?")->execute([$na, $ne, $id]);
                } else {
                    $db->prepare("UPDATE users SET account=? WHERE id=?")->execute([$na, $id]);
                }
            } catch (PDOException $e) {
                if ($e->getCode() !== '23000') throw $e;
                if ($db->inTransaction()) $db->rollBack();
                jsonErr('這個帳號名稱已經有人使用了');
            }
        }
        if ($hash !== null) {
            $db->prepare("UPDATE users SET name=?, title=?, group_id=?, password=? WHERE id=?")
               ->execute([$name, $title, $groupId, $hash, $id]);
        } else {
            $db->prepare("UPDATE users SET name=?, title=?, group_id=? WHERE id=?")
               ->execute([$name, $title, $groupId, $id]);
        }
        if ($db->inTransaction()) $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    if ($isSelf) {
        // 以「鎖定時的資料列＋本次寫入的值」計算新指紋，不重新查詢，避免替提交後的其他併發變更背書
        $self['name']     = $name;
        $self['group_id'] = $groupId;
        if ($hash !== null) $self['password'] = $hash;
        if (!wedding_refresh_login($self)) {
            jsonOk(['relogin' => true, 'message' => '資料已更新，請重新登入']);
        }
    }
    jsonOk();
}

if ($action === 'approve') {
    $id      = (int)($body['id'] ?? 0);
    $groupId = (int)($body['group_id'] ?? 0);
    $title   = trim($body['title'] ?? '');

    if (!$id || !$groupId) jsonErr('請選擇要分配的組別');

    $gchk = $db->prepare("SELECT COUNT(*) FROM `groups` WHERE id = ?");
    $gchk->execute([$groupId]);
    if ($gchk->fetchColumn() == 0) jsonErr('找不到這個組別', 404);

    $stmt = $db->prepare("SELECT status FROM users WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) jsonErr('找不到這筆申請', 404);
    if ($row['status'] !== 'pending') jsonErr('這筆申請已經處理過了');

    $db->prepare("UPDATE users SET status = 'active', group_id = ?, title = ? WHERE id = ?")
       ->execute([$groupId, $title, $id]);

    jsonOk();
}

if ($action === 'reject') {
    $id = (int)($body['id'] ?? 0);
    if (!$id) jsonErr('缺少必要參數');

    $stmt = $db->prepare("SELECT status FROM users WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) jsonErr('找不到這筆申請', 404);
    if ($row['status'] !== 'pending') jsonErr('這筆申請已經處理過了');

    $db->prepare("DELETE FROM users WHERE id = ? AND status = 'pending'")->execute([$id]);
    jsonOk();
}

if ($action === 'delete') {
    $id = (int)($body['id'] ?? 0);
    if ($id === (int)$me['id']) jsonErr('無法刪除自己的帳號');

    $stmt = $db->prepare("SELECT g.is_locked FROM users u LEFT JOIN `groups` g ON g.id = u.group_id WHERE u.id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) jsonErr('找不到這個帳號', 404);
    if ($row['is_locked']) jsonErr('最高權限帳號無法刪除');

    $db->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
    jsonOk();
}

jsonErr('未知的操作');
