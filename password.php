<?php
// 修改密碼（第 4a 批）：需登入；只能改自己的密碼，須輸入目前密碼。忘記密碼請由管理者重設。
require_once __DIR__ . '/includes/auth.php';
requireLogin();
$csrf = csrfToken();
$homeUrl = wedding_home_url() ?? '/wedding/login.php'; // G14：返回系統＝第一個有權限的功能頁
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>修改密碼 · 婚禮管理系統</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@2.44.0/tabler-icons.min.css">
<link rel="stylesheet" href="/wedding/assets/css/main.css">
</head>
<body>
<div class="login-wrap">
  <div class="login-box">
    <h1>修改密碼</h1>
    <p>帳號：<b><?= htmlspecialchars(currentUser()['name']) ?></b></p>

    <div id="form-area">
      <div id="alert"></div>
      <div class="form-group">
        <label>目前密碼</label>
        <input type="password" id="cur-pw" autocomplete="current-password" autofocus>
      </div>
      <div class="form-group">
        <label>新密碼</label>
        <input type="password" id="new-pw" autocomplete="new-password" placeholder="至少 8 個字元">
      </div>
      <div class="form-group">
        <label>確認新密碼</label>
        <input type="password" id="new-pw2" autocomplete="new-password" placeholder="再輸入一次新密碼">
      </div>
      <button class="btn btn-primary" id="submit-btn" style="width:100%;justify-content:center;padding:10px" onclick="submitChange()">
        <i class="ti ti-lock"></i> 更新密碼
      </button>
    </div>

    <div id="done-area" style="display:none;text-align:center;padding:12px 0">
      <div style="font-size:40px;color:#3B6D11;margin-bottom:8px"><i class="ti ti-circle-check"></i></div>
      <div style="font-size:14px;margin-bottom:6px" id="done-msg"></div>
    </div>

    <a class="back-link" href="<?= htmlspecialchars($homeUrl, ENT_QUOTES, 'UTF-8') ?>">&larr; 返回系統</a>
  </div>
</div>

<script>
const CSRF = <?= json_encode($csrf) ?>;

function esc(s){ return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
function setAlert(msg){
  document.getElementById('alert').innerHTML = msg ? '<div class="alert alert-error">' + esc(msg) + '</div>' : '';
}

async function submitChange(){
  var cur = document.getElementById('cur-pw').value;
  var pw  = document.getElementById('new-pw').value;
  var pw2 = document.getElementById('new-pw2').value;
  setAlert('');
  // 前端檢查只是提示，伺服器端會再檢查
  if (!cur || !pw) { setAlert('請填寫目前密碼與新密碼'); return; }
  if (pw.length < 8) { setAlert('新密碼至少需要 8 個字元'); return; }
  if (pw !== pw2) { setAlert('兩次輸入的新密碼不一致'); return; }

  var btn = document.getElementById('submit-btn');
  btn.disabled = true;
  try {
    var res = await fetch('/wedding/api/change_password.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': CSRF },
      body: new URLSearchParams({ current_password: cur, new_password: pw, new_password2: pw2 })
    });
    if (res.status === 401) { location.href = '/wedding/login.php'; return; }
    var data = await res.json();
    if (!data.ok) { setAlert(data.error); return; }
    var d = data.data || {};
    if (d.relogin) { alert(d.message || '密碼已更新，請用新密碼重新登入'); location.href = '/wedding/login.php'; return; }
    document.getElementById('form-area').style.display = 'none';
    document.getElementById('done-msg').textContent = d.message || '密碼已更新';
    document.getElementById('done-area').style.display = '';
  } catch (e) {
    setAlert('連線失敗，請稍後再試');
  } finally {
    btn.disabled = false;
  }
}
</script>
</body>
</html>
