<?php
// 首次登入設定頁（使用者 2026-10-18 提出的設計）：管理者建立的帳號第一次登入時，設定個人信箱與新密碼。
require_once __DIR__ . '/includes/auth.php';
requireLogin();
$me = wedding_auth_row();
// G14：完成設定後的去處＝第一個有權限的功能頁；零權限時交給 login.php 顯示無權限頁
$homeUrl = wedding_home_url() ?? '/wedding/login.php';
if (!wedding_is_placeholder_email($me['email'] ?? '')) {
    header('Location: ' . $homeUrl);
    exit;
}
$csrf = csrfToken();
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>首次登入設定 · 婚禮管理系統</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@2.44.0/tabler-icons.min.css">
<link rel="stylesheet" href="/wedding/assets/css/main.css">
</head>
<body>
<div class="login-wrap">
  <div class="login-box">
    <h1>首次登入設定</h1>
    <p>為了保護您的帳號，第一次登入請設定您的個人信箱與新密碼</p>

    <div id="alert"></div>
    <div class="form-group">
      <label>個人信箱</label>
      <input type="email" id="f-email" autocomplete="email" placeholder="example@mail.com" autofocus>
      <div class="form-hint" id="email-msg" style="min-height:18px"></div>
    </div>
    <div class="form-group">
      <label>新密碼</label>
      <input type="password" id="new-pw" autocomplete="new-password" placeholder="至少 8 個字元">
      <div class="form-hint" id="pw-msg" style="min-height:18px"></div>
    </div>
    <div class="form-group">
      <label>確認新密碼</label>
      <input type="password" id="new-pw2" autocomplete="new-password" placeholder="再輸入一次新密碼">
      <div class="form-hint" id="pw2-msg" style="min-height:18px"></div>
    </div>
    <button class="btn btn-primary" id="submit-btn" style="width:100%;justify-content:center;padding:10px" onclick="submitSetup()" disabled>
      <i class="ti ti-check"></i> 完成設定
    </button>

    <a class="back-link" href="/wedding/logout.php">登出</a>
  </div>
</div>

<script>
var HOME_URL = <?= json_encode($homeUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>; // G14
const CSRF = <?= json_encode($csrf) ?>;
var emailOk = false;   // 只有伺服器比對結果為「可用」才是 true
var pwOk = false;      // 新密碼長度足夠且兩次相同才是 true
var seq = 0;           // 只採用最新一次比對的結果
var timer = null;

function esc(s){ return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
function setAlert(msg){
  document.getElementById('alert').innerHTML = msg ? '<div class="alert alert-error">' + esc(msg) + '</div>' : '';
}
function setMsg(id, msg, good){
  var el = document.getElementById(id);
  el.textContent = msg;
  el.style.color = good ? '#3B6D11' : '#B23A22';
}
function setEmailMsg(msg, good){ setMsg('email-msg', msg, good); }
function refreshBtn(){
  document.getElementById('submit-btn').disabled = !(emailOk && pwOk);
}
function setOk(v){
  emailOk = v;
  refreshBtn();
}

// 密碼即時檢查：長度至少 8、兩次相同；任一欄變動都重新比對
function checkPw(){
  var pw  = document.getElementById('new-pw').value;
  var pw2 = document.getElementById('new-pw2').value;
  if (!pw) setMsg('pw-msg', '', false);
  else if (pw.length < 8) setMsg('pw-msg', '密碼至少需要 8 個字元', false);
  else setMsg('pw-msg', '', true);
  if (!pw2) setMsg('pw2-msg', '', false);
  else if (pw2 !== pw) setMsg('pw2-msg', '兩次輸入的密碼不一致', false);
  else if (pw.length >= 8) setMsg('pw2-msg', '密碼確認無誤', true);
  else setMsg('pw2-msg', '', false);
  pwOk = pw.length >= 8 && pw === pw2;
  refreshBtn();
}
document.getElementById('new-pw').addEventListener('input', checkPw);
document.getElementById('new-pw2').addEventListener('input', checkPw);

async function post(params){
  var res = await fetch('/wedding/api/first_setup.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': CSRF },
    body: new URLSearchParams(params)
  });
  if (res.status === 401) { location.href = '/wedding/login.php'; return null; }
  var data = await res.json();
  if (!data.ok && data.data && data.data.done) { location.href = HOME_URL; return null; }
  return data;
}

// 輸入當下即時比對：停止輸入約 0.4 秒後才查詢，格式不完整時只在頁面提示
document.getElementById('f-email').addEventListener('input', function(){
  var v = this.value.trim();
  var my = ++seq;
  setOk(false);
  clearTimeout(timer);
  if (!v) { setEmailMsg('', false); return; }
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) { setEmailMsg('信箱格式不正確', false); return; }
  setEmailMsg('比對中…', true);
  timer = setTimeout(async function(){
    try {
      var data = await post({ action: 'check_email', email: v });
      if (my !== seq || !data) return;             // 已有更新的輸入，忽略舊結果
      if (!data.ok) { setEmailMsg(data.error || '比對失敗，請稍後再試', false); return; }
      if (data.data.status === 'ok') { setEmailMsg('此信箱可以使用', true); setOk(true); }
      else { setEmailMsg(data.data.message, false); }
    } catch (e) {
      if (my === seq) setEmailMsg('連線失敗，請稍後再試', false);
    }
  }, 400);
});

async function submitSetup(){
  if (!emailOk || !pwOk) return;
  var email = document.getElementById('f-email').value.trim();
  var pw  = document.getElementById('new-pw').value;
  var pw2 = document.getElementById('new-pw2').value;
  setAlert('');
  if (pw.length < 8) { setAlert('新密碼至少需要 8 個字元'); return; }
  if (pw !== pw2) { setAlert('兩次輸入的新密碼不一致'); return; }

  var btn = document.getElementById('submit-btn');
  btn.disabled = true;
  try {
    var data = await post({ action: 'submit', email: email, new_password: pw, new_password2: pw2 });
    if (!data) return;
    if (!data.ok) {
      if (data.data && data.data.field === 'email') { setEmailMsg(data.error, false); setOk(false); return; }
      setAlert(data.error);
      return;
    }
    var d = data.data || {};
    if (d.relogin) { alert(d.message); location.href = '/wedding/login.php'; return; }
    location.href = HOME_URL;
  } catch (e) {
    setAlert('連線失敗，請稍後再試');
  } finally {
    refreshBtn();
  }
}
</script>
</body>
</html>
