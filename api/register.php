<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/rate_limit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonErr('無效請求');
}

verifyCsrf();

$db     = getDB();
$action = $_POST['action'] ?? '';

if ($action === 'submit') {
    // 限速（第 4c 批）L8：同一 IP 1 小時 15 次，只計成功送出（欄位錯誤等提早結束者自動釋放、不計）
    $rl = ['ok' => true, 'tok' => null];
    $rlIp = rl_client_ip();
    if ($rlIp !== null) {
        try { $rl = rl_begin('register_ip', $rlIp, 15, 3600, 0); } catch (RateLimitUnavailable $e) { rl_json_503($e); }
        if (!$rl['ok']) rl_json_429($rl['retry'], '申請次數過多，請稍後再試');
    }
    $name     = trim($_POST['name']     ?? '');
    $account  = trim($_POST['account']  ?? '');
    $password = $_POST['password']      ?? '';
    $email    = trim($_POST['email']    ?? '');
    $phone    = preg_replace('/[^0-9]/', '', trim($_POST['phone'] ?? ''));

    $errors = [];
    if ($name === '')    $errors['name']    = '請輸入姓名';
    if ($account === '') $errors['account'] = '請輸入帳號';
    if (strlen($password) < 8) $errors['password'] = '密碼至少需要 8 個字元';
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors['email'] = '請輸入有效的電子信箱';
    if (!preg_match('/^09\d{8}$/', $phone)) $errors['phone'] = '請輸入正確的手機號碼（09 開頭，共 10 碼）';

    // 逐一檢查重複，逐欄位回報，方便前端在對應欄位下顯示錯誤訊息
    if (!isset($errors['name'])) {
        $s = $db->prepare("SELECT COUNT(*) FROM users WHERE name = ?");
        $s->execute([$name]);
        if ($s->fetchColumn() > 0) $errors['name'] = '此姓名已被使用，若為本人請聯絡管理者';
    }
    if (!isset($errors['account'])) {
        $s = $db->prepare("SELECT COUNT(*) FROM users WHERE account = ?");
        $s->execute([$account]);
        if ($s->fetchColumn() > 0) $errors['account'] = '此帳號已被註冊';
    }
    if (!isset($errors['email'])) {
        $s = $db->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
        $s->execute([$email]);
        if ($s->fetchColumn() > 0) $errors['email'] = '此信箱已被註冊';
    }
    if (!isset($errors['phone'])) {
        $s = $db->prepare("SELECT COUNT(*) FROM users WHERE phone = ?");
        $s->execute([$phone]);
        if ($s->fetchColumn() > 0) $errors['phone'] = '此電話已被註冊';
    }

    if ($errors) {
        http_response_code(422);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'errors' => $errors]);
        exit;
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);

    try {
        $db->prepare("INSERT INTO users (name, account, password, email, phone, role, status, group_id)
            VALUES (?, ?, ?, ?, ?, 'staff', 'pending', NULL)")
           ->execute([$name, $account, $hash, $email, $phone]);
    } catch (PDOException $e) {
        // race condition：兩人幾乎同時送出重複的資料，資料庫唯一限制會擋下第二筆
        jsonErr('這筆資料剛好被別人搶先註冊了，請重新確認後再試一次');
    }

    if ($rl['tok'] !== null) {
        try { rl_finish($rl['tok'], true); } catch (Throwable $e) { wedding_log('RATE_LIMIT', $e); }
    }
    jsonOk(['message' => '申請已送出，請等待管理者審核']);
}

jsonErr('未知的操作');
