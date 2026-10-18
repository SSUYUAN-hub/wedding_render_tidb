<?php
// 本人修改密碼（第 4a 批）：需登入＋CSRF；目標一律是 Session 中的使用者，不接受前端傳帳號或 id。
// 決定 (1)：成功後目前瀏覽器保留登入（換 Session ID、更新指紋），其他裝置因指紋不符而登出。
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/rate_limit.php';
requireLogin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('無效請求', 405);
verifyCsrf();

$cur  = (string)($_POST['current_password'] ?? '');
$new  = (string)($_POST['new_password'] ?? '');
$new2 = (string)($_POST['new_password2'] ?? '');
if ($cur === '' || $new === '') jsonErr('請填寫目前密碼與新密碼');
if ($new !== $new2)            jsonErr('兩次輸入的新密碼不一致');
if (strlen($new) < 8)          jsonErr('新密碼至少需要 8 個字元');
if ($new === $cur)             jsonErr('新密碼不可與目前密碼相同');

// 限速（第 4c 批）L4：同一使用者 15 分鐘「目前密碼不正確」5 次 → 暫停 15 分鐘
try {
    $rl = rl_begin('chpw_user', (string)(int)$_SESSION['user_id'], 5, 900, 900);
} catch (RateLimitUnavailable $e) {
    rl_json_503($e);
}
if (!$rl['ok']) rl_json_429($rl['retry'], '嘗試次數過多，請 ' . rl_minutes($rl['retry']) . ' 分鐘後再試');

$db = getDB();
$db->beginTransaction();
try {
    // 鎖定後再驗一次：仍是 active 且指紋與 Session 相符，避免併發停用／降權後沿用舊權限
    $u = wedding_lock_current_user($db);
    if ($u === null) {
        $db->rollBack();
        wedding_reject_login();
    }
    $curOk = password_verify($cur, $u['password']);
    try { rl_finish($rl['tok'], !$curOk); } catch (Throwable $e) { wedding_log('RATE_LIMIT', $e); }
    if (!$curOk) {
        $db->rollBack();
        jsonErr('目前密碼不正確');
    }
    $hash = password_hash($new, PASSWORD_DEFAULT);
    $upd = $db->prepare("UPDATE users SET password = ? WHERE id = ? AND password = ?");
    $upd->execute([$hash, (int)$u['id'], $u['password']]);
    if ($upd->rowCount() !== 1) {
        $db->rollBack();
        jsonErr('密碼更新失敗，請重新整理後再試', 409);
    }
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
}

// 已提交：之後不回退密碼。Session 切換失敗時要求以新密碼重新登入
$u['password'] = $hash;
if (!wedding_refresh_login($u)) {
    jsonOk(['relogin' => true, 'message' => '密碼已更新，請用新密碼重新登入']);
}
jsonOk(['message' => '密碼已更新，其他裝置已登出']);
