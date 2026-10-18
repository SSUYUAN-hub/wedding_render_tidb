<?php
// 首次登入設定（使用者 2026-10-18 提出的設計）：管理者建立的帳號（佔位信箱 帳號@wedding.local）
// 第一次登入須設定個人信箱與新密碼。需登入＋帳號指紋＋CSRF；不是未登入可用的入口。
//   action=check_email：即時比對信箱（格式／佔位／重複），只回結果代碼，不回傳任何其他帳號資料
//   action=submit：交易內鎖定再驗後更新信箱與密碼；成功保留目前登入、其他裝置登出
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/rate_limit.php';
requireLogin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('無效請求', 405);
verifyCsrf();

const FS_MSG = [
    'invalid'     => '信箱格式不正確',
    'placeholder' => '請輸入您的個人信箱',
    'duplicate'   => '此信箱已有人使用，請更換其他信箱',
];

// 回傳 'ok' 或 FS_MSG 的代碼；比對不分大小寫、去前後空白，排除自己
function fs_check_email(PDO $db, string $email, int $selfId): string {
    if ($email === '' || strlen($email) > 100 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) return 'invalid';
    if (wedding_is_placeholder_email($email)) return 'placeholder';
    $s = $db->prepare("SELECT COUNT(*) FROM users WHERE LOWER(TRIM(email)) = ? AND id <> ?");
    $s->execute([$email, $selfId]);
    return (int)$s->fetchColumn() > 0 ? 'duplicate' : 'ok';
}

$db     = getDB();
$me     = wedding_auth_row();
$action = (string)($_POST['action'] ?? '');
$email  = strtolower(trim((string)($_POST['email'] ?? '')));

if (!wedding_is_placeholder_email($me['email'])) {
    jsonErr('已完成首次設定', 409, ['done' => true]);
}

if ($action === 'check_email') {
    // 限速（第 4c 批）L5：同一使用者 1 分鐘 60 次比對
    try { $rl = rl_hit('setup_check_user', (string)(int)$me['id'], 60, 60); } catch (RateLimitUnavailable $e) { rl_json_503($e); }
    if (!$rl['ok']) rl_json_429($rl['retry'], '操作太頻繁，請稍候再試');
    $r = fs_check_email($db, $email, (int)$me['id']);
    jsonOk(['status' => $r, 'message' => $r === 'ok' ? '' : FS_MSG[$r]]);
}

if ($action !== 'submit') jsonErr('未知的操作');

$pw  = (string)($_POST['new_password'] ?? '');
$pw2 = (string)($_POST['new_password2'] ?? '');
if (strlen($pw) < 8) jsonErr('新密碼至少需要 8 個字元');
if ($pw !== $pw2)    jsonErr('兩次輸入的新密碼不一致');

$db->beginTransaction();
try {
    $u = wedding_lock_current_user($db);
    if ($u === null) {
        $db->rollBack();
        wedding_reject_login();
    }
    if (!wedding_is_placeholder_email($u['email'])) {      // 另一個分頁已完成：不覆寫
        $db->rollBack();
        jsonErr('已完成首次設定', 409, ['done' => true]);
    }
    $r = fs_check_email($db, $email, (int)$u['id']);         // 送出時再比對一次
    if ($r !== 'ok') {
        $db->rollBack();
        jsonErr(FS_MSG[$r], 400, ['field' => 'email', 'status' => $r]);
    }
    if (password_verify($pw, $u['password'])) {
        $db->rollBack();
        jsonErr('新密碼不可與目前密碼相同');
    }
    $hash = password_hash($pw, PASSWORD_DEFAULT);
    $upd = $db->prepare("UPDATE users SET email = ?, password = ? WHERE id = ? AND password = ? AND email = ?");
    try {
        $upd->execute([$email, $hash, (int)$u['id'], $u['password'], $u['email']]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {                     // 同時有人用了同一信箱（唯一限制）
            $db->rollBack();
            jsonErr(FS_MSG['duplicate'], 400, ['field' => 'email', 'status' => 'duplicate']);
        }
        throw $e;
    }
    if ($upd->rowCount() !== 1) {
        $db->rollBack();
        jsonErr('設定失敗，請重新整理後再試', 409);
    }
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
}

$u['email'] = $email;
$u['password'] = $hash;
if (!wedding_refresh_login($u)) {
    jsonOk(['relogin' => true, 'message' => '設定完成，請用新密碼重新登入']);
}
jsonOk(['message' => '設定完成']);
