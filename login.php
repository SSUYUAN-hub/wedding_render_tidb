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

// G17（2026-11-04）：頁首顯示新人名字，讀法同 checkin_lookup.php（只讀）
require_once __DIR__ . '/includes/wedding_info.php';
$w = getDB()->prepare("SELECT title, groom, bride FROM weddings WHERE id = ?");
$w->execute([1]);
$w = $w->fetch() ?: [];
$groom = htmlspecialchars($w['groom'] ?? '新郎', ENT_QUOTES, 'UTF-8');
$bride = htmlspecialchars($w['bride'] ?? '新娘', ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>登入｜<?= htmlspecialchars(wedding_site_title($w), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Noto+Serif+TC:wght@400;500&family=Cormorant+Garamond:ital,wght@0,400;1,400&family=Noto+Sans+TC:wght@400;500&display=swap" rel="stylesheet">
<style>
/* G17：比照 checkin_lookup.php 的頁面風格 */
:root{--paper:#f8f4ec;--white:#fffdf9;--ink:#3d362e;--soft:#74695c;--gold:#9c7f52;--line:#e5d9c5;}
*{box-sizing:border-box;margin:0;padding:0;}
body{min-height:100vh;min-height:100dvh;background:var(--paper);color:var(--ink);padding:42px 22px 32px;font-family:"Noto Sans TC",-apple-system,BlinkMacSystemFont,"Microsoft JhengHei",sans-serif;position:relative;}
.floral{position:absolute;top:18px;left:0;width:108px;opacity:.65;pointer-events:none;mix-blend-mode:multiply;}
.box{width:100%;max-width:410px;margin:auto;position:relative;}
.header{text-align:center;margin-bottom:28px;}
.eyebrow{font-family:"Cormorant Garamond",serif;font-size:12px;letter-spacing:.25em;color:var(--gold);margin-bottom:15px;}
.names{font-family:"Noto Serif TC",serif;font-size:24px;font-weight:500;letter-spacing:.04em;line-height:1.5;overflow-wrap:anywhere;}
.names span{font-family:"Cormorant Garamond",serif;font-style:italic;color:var(--gold);margin:0 7px;}
.header-line{width:38px;height:1px;background:var(--gold);margin:18px auto;}
.sub{font-family:"Cormorant Garamond",serif;font-size:20px;color:var(--gold);font-style:italic;}
.panel{background:var(--white);border:1px solid var(--line);border-radius:18px;padding:30px 28px;box-shadow:0 12px 34px rgba(77,65,50,.06);}
.title{font-family:"Noto Serif TC",serif;text-align:center;font-size:22px;font-weight:500;letter-spacing:.03em;line-height:1.6;margin-bottom:8px;}
.welcome{text-align:center;font-size:13px;color:var(--soft);line-height:1.8;margin-bottom:26px;}
.err{font-size:14px;color:#a33d35;line-height:1.8;text-align:center;margin:-8px 0 18px;overflow-wrap:anywhere;}
.g{margin-bottom:20px;}
.g label{display:block;font-size:14px;margin-bottom:8px;}
.g input{width:100%;min-width:0;background:#fbf8f2;border:1px solid #d9c6a5;border-radius:9px;padding:14px;font-family:inherit;font-size:16px;color:var(--ink);min-height:52px;}
.g input::placeholder{color:#877a69;font-size:14px;}
.g input:focus-visible{outline:2px solid var(--gold);outline-offset:2px;}
.btn{display:block;width:100%;border:1px solid var(--gold);border-radius:999px;background:var(--gold);color:#fff;font:500 15px "Noto Sans TC",sans-serif;letter-spacing:.08em;padding:13px 18px;min-height:48px;cursor:pointer;}
.links{display:flex;justify-content:center;gap:12px;margin-top:14px;}
.links a{display:inline-flex;align-items:center;min-height:44px;padding:10px 8px;color:var(--gold);font-size:14px;text-decoration:underline;text-underline-offset:5px;}
.links a:hover{color:var(--ink);}
.home-nav{display:flex;justify-content:center;margin-top:6px;}
.back-home{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:10px 14px;color:var(--gold);font-size:13px;letter-spacing:.06em;text-decoration:underline;text-decoration-thickness:1px;text-underline-offset:6px;}
.back-home:hover{color:var(--ink);}
@media(max-width:380px){body{padding:34px 16px 28px;}.panel{padding:26px 20px;}.names{font-size:22px;}.title{font-size:20px;}.floral{width:80px;}}
</style>
</head>
<body>
<img class="floral" src="/wedding/assets/images/floral-left.png" alt="">
<div class="box">
  <header class="header">
    <p class="eyebrow">WEDDING MANAGEMENT</p>
    <p class="names"><?= $groom ?><span>&amp;</span><?= $bride ?></p>
    <div class="header-line"></div>
    <p class="sub">Better Together</p>
  </header>
  <form class="panel" method="POST">
    <h1 class="title">婚禮管理系統</h1>
    <p class="welcome">請登入您的帳號以繼續</p>
    <?php if ($error): ?>
      <p class="err" role="alert"><?= htmlspecialchars($error) ?></p>
    <?php endif; ?>
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['login_csrf']) ?>">
    <div class="g">
      <label for="l-account">帳號</label>
      <input type="text" id="l-account" name="account" value="<?= htmlspecialchars($_POST['account'] ?? '') ?>" placeholder="請輸入登入帳號" autofocus required>
    </div>
    <div class="g">
      <label for="l-password">密碼</label>
      <input type="password" id="l-password" name="password" placeholder="請輸入密碼" required>
    </div>
    <button type="submit" class="btn">登入</button>
    <div class="links">
      <a href="/wedding/edit.php">修改密碼</a>
      <a href="/wedding/register.php">建立帳號</a>
    </div>
  </form>
  <nav class="home-nav" aria-label="婚禮首頁"><a class="back-home" href="/wedding/index.php">返回婚禮首頁</a></nav>
</div>
</body>
</html>
