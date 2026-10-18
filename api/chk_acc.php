<?php
// 忘記密碼：帳號＋註冊信箱重設（原本設計，使用者 2026-10-18 決定恢復，最高權限帳號同樣適用）。
// 2026-10-18 加入：防偽檢查（CSRF）；佔位信箱（帳號@wedding.local，尚未完成首次登入設定）一律視為比對不符。
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/rate_limit.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['ok' => false, 'error' => '無效請求']);
    exit;
}

$csrfSess = (string)($_SESSION['csrf'] ?? '');
if ($csrfSess === '' || !hash_equals($csrfSess, (string)($_POST['csrf'] ?? ''))) {
    echo json_encode(['ok' => false, 'error' => '頁面已過期，請重新整理後再試']);
    exit;
}

$db      = getDB();
$action  = $_POST['action']  ?? '';
$account = trim($_POST['account'] ?? '');
$email   = trim($_POST['email']   ?? '');

if (!$account || !$email) {
    echo json_encode(['ok' => false, 'error' => '請輸入帳號與註冊信箱']);
    exit;
}

// 限速（第 4c 批）L3：帳號＋IP 5 次／帳號 20 次／IP 30 次（1 小時），暫停 15 分鐘；只計「帳號或信箱不正確」
$rlIp = rl_client_ip();
$rlAcct = rl_norm($account);
try {
    $rl = rl_begin_all([
        ['fp_acct_ip', $rlIp === null ? null : $rlAcct . '|' . $rlIp, 5, 3600, 900],
        ['fp_acct', $rlAcct, 20, 3600, 900],
        ['fp_ip', $rlIp, 30, 3600, 900],
    ]);
} catch (RateLimitUnavailable $e) {
    rl_json_503($e);
}
if (!$rl['ok']) rl_json_429($rl['retry'], '嘗試次數過多，請 ' . rl_minutes($rl['retry']) . ' 分鐘後再試');

// 核對「帳號 + 註冊信箱」是否為同一位使用者
// 信箱作為找回密碼的身份驗證依據，不用來登入
$stmt = $db->prepare("SELECT * FROM users WHERE account = ? LIMIT 1");
$stmt->execute([$account]);
$user = $stmt->fetch();

$matched = $user && !wedding_is_placeholder_email($user['email']) && strcasecmp($user['email'], $email) === 0;
rl_finish_all($rl['toks'], !$matched);   // 比對成功不計入；之後的欄位錯誤也不會再計入
if (!$matched) {
    echo json_encode(['ok' => false, 'error' => '帳號或信箱不正確，請確認後再試一次']);
    exit;
}

if ($action === 'verify') {
    echo json_encode(['ok' => true, 'data' => ['name' => $user['name']]]);
    exit;
}

if ($action === 'reset') {
    $newPassword = $_POST['new_password'] ?? '';
    if (strlen($newPassword) < 8) {
        echo json_encode(['ok' => false, 'error' => '新密碼至少需要 8 個字元']);
        exit;
    }
    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
    $db->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$hash, $user['id']]);
    echo json_encode(['ok' => true, 'data' => ['message' => '密碼已更新成功']]);
    exit;
}

echo json_encode(['ok' => false, 'error' => '未知的操作']);
