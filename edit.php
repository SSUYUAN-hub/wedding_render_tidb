<?php
// 忘記密碼（帳號＋註冊信箱）：流程與畫面為原本設計；2026-10-18 僅加入不顯示的防偽檢查（CSRF）
require_once __DIR__ . '/includes/auth.php';
$csrf = csrfToken();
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
    <p id="page-sub">請先驗證身份，確認是本人操作</p>

    <div class="steps">
      <div class="step-dot active" id="dot-1">1</div>
      <div class="step-line"></div>
      <div class="step-dot" id="dot-2">2</div>
      <div class="step-line"></div>
      <div class="step-dot" id="dot-3">3</div>
    </div>

    <div id="step-1">
      <div id="alert-1"></div>
      <div class="form-group">
        <label>帳號</label>
        <input type="text" id="acc" placeholder="請輸入登入帳號" autofocus>
      </div>
      <div class="form-group">
        <label>註冊信箱</label>
        <input type="email" id="email" placeholder="請輸入註冊時填寫的信箱">
        <div class="form-hint">用來確認是帳號本人，僅用於身份驗證，不會用於登入</div>
      </div>
      <button class="btn btn-primary" style="width:100%;justify-content:center;padding:10px" onclick="verifyIdentity()">
        <i class="ti ti-shield-check"></i> 驗證身份
      </button>
    </div>

    <div id="step-2" style="display:none">
      <div id="alert-2"></div>
      <div class="alert alert-success" style="margin-bottom:18px">
        <i class="ti ti-check"></i> 身份驗證成功，帳號：<b id="verified-acc"></b>
      </div>
      <div class="form-group">
        <label>新密碼</label>
        <input type="password" id="new-pw" placeholder="至少 8 個字元">
      </div>
      <div class="form-group">
        <label>確認新密碼</label>
        <input type="password" id="new-pw2" placeholder="再輸入一次新密碼">
      </div>
      <button class="btn btn-primary" style="width:100%;justify-content:center;padding:10px" onclick="submitNewPassword()">
        <i class="ti ti-lock"></i> 更新密碼
      </button>
    </div>

    <div id="step-3" style="display:none;text-align:center;padding:12px 0">
      <div style="font-size:40px;color:#3B6D11;margin-bottom:8px"><i class="ti ti-circle-check"></i></div>
      <div style="font-size:14px;margin-bottom:6px">密碼已更新成功</div>
      <div style="font-size:12px;color:#8A7D6A">請使用新密碼重新登入</div>
    </div>

    <a class="back-link" href="/wedding/login.php">&larr; 返回登入頁</a>
  </div>
</div>

<script>
var CSRF = <?= json_encode($csrf) ?>;
var verifiedAccount = '';
var verifiedEmail   = '';

function esc(s){ return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

function setAlert(target, type, msg){
  var el = document.getElementById(target);
  el.innerHTML = msg ? '<div class="alert alert-' + type + '">' + esc(msg) + '</div>' : '';
}

function goStep(n){
  [1,2,3].forEach(function(i){
    document.getElementById('step-' + i).style.display = (i === n ? '' : 'none');
    var dot = document.getElementById('dot-' + i);
    dot.classList.remove('active','done');
    if (i < n) dot.classList.add('done');
    if (i === n) dot.classList.add('active');
  });
  var subs = {
    1: '請先驗證身份，確認是本人操作',
    2: '請設定您的新密碼',
    3: '修改密碼流程已完成'
  };
  document.getElementById('page-sub').textContent = subs[n];
}

async function verifyIdentity(){
  var acc   = document.getElementById('acc').value.trim();
  var email = document.getElementById('email').value.trim();
  setAlert('alert-1', 'error', '');

  if (!acc || !email) {
    setAlert('alert-1', 'error', '請輸入帳號與註冊信箱');
    return;
  }

  var res = await fetch('/wedding/api/chk_acc.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: 'csrf=' + encodeURIComponent(CSRF) + '&action=verify&account=' + encodeURIComponent(acc) + '&email=' + encodeURIComponent(email)
  });
  var data = await res.json();

  if (!data.ok) {
    setAlert('alert-1', 'error', data.error);
    return;
  }

  verifiedAccount = acc;
  verifiedEmail   = email;
  document.getElementById('verified-acc').textContent = acc;
  goStep(2);
}

async function submitNewPassword(){
  var pw  = document.getElementById('new-pw').value;
  var pw2 = document.getElementById('new-pw2').value;
  setAlert('alert-2', 'error', '');

  if (pw.length < 8) {
    setAlert('alert-2', 'error', '新密碼至少需要 8 個字元');
    return;
  }
  if (pw !== pw2) {
    setAlert('alert-2', 'error', '兩次輸入的密碼不一致');
    return;
  }

  var res = await fetch('/wedding/api/chk_acc.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: 'csrf=' + encodeURIComponent(CSRF) + '&action=reset&account=' + encodeURIComponent(verifiedAccount) +
          '&email=' + encodeURIComponent(verifiedEmail) +
          '&new_password=' + encodeURIComponent(pw)
  });
  var data = await res.json();

  if (!data.ok) {
    setAlert('alert-2', 'error', data.error);
    return;
  }

  goStep(3);
}
</script>
</body>
</html>
