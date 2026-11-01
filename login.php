<?php
require_once __DIR__ . '/includes/auth.php'; // 由 auth.php 啟動 Session
require_once __DIR__ . '/includes/rate_limit.php';

if (!empty($_SESSION['user_id'])) {
    // G14：先驗證登入（失效→清除並回登入頁；佔位信箱→首次設定頁），再進第一個有權限的功能頁
    requireLogin();
    $home = wedding_home_url();
    if ($home === null) denyAccess();
    header('Location: ' . $home);
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $account  = trim((string)($_POST['account'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    $csrfSess = (string)($_SESSION['login_csrf'] ?? '');
    if ($csrfSess === '' || !hash_equals($csrfSess, (string)($_POST['csrf'] ?? ''))) {
        $error = '頁面已過期，請重新整理後再登入';
    } elseif ($account === '' || $password === '') {
        $error = '請填寫帳號與密碼';
    } else {
        // 限速（第 4c 批）：L1 帳號＋IP、L1b 帳號、L2 IP；只計已確認的密碼錯誤
        $rlIp = rl_client_ip();
        $rlAcct = rl_norm($account);
        try {
            $rl = rl_begin_all([
                ['login_acct_ip', $rlIp === null ? null : $rlAcct . '|' . $rlIp, 5, 900, 900],
                ['login_acct', $rlAcct, 30, 3600, 900],
                ['login_ip', $rlIp, 30, 900, 900],
            ]);
        } catch (RateLimitUnavailable $e) {
            wedding_log('RATE_LIMIT', $e);
            $rl = null;
        }
    }
    if ($error === '' && $rl === null) {
        http_response_code(503);
        $error = '系統忙碌，請稍後再試';
    } elseif ($error === '' && !$rl['ok']) {
        http_response_code(429);
        header('Retry-After: ' . $rl['retry']);
        $error = '嘗試次數過多，請 ' . rl_minutes($rl['retry']) . ' 分鐘後再試';
    } elseif ($error === '') {
        $stmt = getDB()->prepare("SELECT id, name, email, password, group_id, role, status FROM users WHERE account = ? LIMIT 1");
        $stmt->execute([$account]);
        $user = $stmt->fetch();

        if ($user) {
            $valid = password_verify($password, $user['password']);
        } else {
            // 帳號不存在時仍做一次同成本的雜湊運算，讓回應時間與「密碼錯誤」相近
            password_verify($password, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT));
            $valid = false;
        }

        // 密碼正確（不論後續狀態）→ 不計失敗，並清除「帳號＋IP」的失敗紀錄；密碼錯誤 → 計入
        rl_finish_all($rl['toks'], !$valid, $valid ? ['login_acct_ip'] : []);

        if (!$valid) {
            $error = '帳號或密碼錯誤';
        } elseif ($user['status'] === 'pending') {
            $error = '此帳號尚在審核中，請等待管理者審核通過並分配權限後再登入';
        } elseif ($user['status'] !== 'active') {
            $error = '帳號或密碼錯誤';
        } elseif (!wedding_login_session($user)) {
            $error = '登入失敗，請再試一次';
        } elseif (wedding_is_placeholder_email($user['email'])) {
            header('Location: /wedding/first_setup.php'); // 管理者建立的帳號：首次登入先設定信箱與密碼
            exit;
        } else {
            // G14：新登入的 Session 已由 wedding_login_session 建立，依權限進第一個功能頁；零權限顯示無權限頁
            $home = wedding_home_url();
            if ($home === null) denyAccess();
            header('Location: ' . $home);
            exit;
        }
    }
}

if (empty($_SESSION['login_csrf'])) {
    $_SESSION['login_csrf'] = bin2hex(random_bytes(32));
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>登入 · 婚禮管理系統</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@2.44.0/tabler-icons.min.css">
<link rel="stylesheet" href="/wedding/assets/css/main.css">
</head>
<body>
<div class="login-wrap">
  <div class="login-box">
    <h1>💍 婚禮管理系統</h1>
    <p>請登入您的帳號以繼續</p>

    <?php if ($error): ?>
      <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="POST">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['login_csrf']) ?>">
      <div class="form-group">
        <label>帳號</label>
        <input type="text" name="account" value="<?= htmlspecialchars($_POST['account'] ?? '') ?>" placeholder="請輸入登入帳號" autofocus required>
      </div>
      <div class="form-group">
        <label>密碼</label>
        <input type="password" name="password" placeholder="請輸入密碼" required>
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center;padding:10px">
        <i class="ti ti-login"></i> 登入
      </button>
    </form>

    <p style="margin-top:16px;font-size:12px;color:#8A7D6A;text-align:center;display:flex;gap:8px;justify-content:center">
      <button class="btn" onclick="location.href='edit.php'">修改密碼</button>
      <button class="btn" onclick="location.href='register.php'">建立帳號</button>
    </p>
  </div>
</div>
</body>
</html>
