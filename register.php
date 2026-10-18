<?php
require_once __DIR__ . '/includes/auth.php';

if (!empty($_SESSION['user_id'])) {
    header('Location: /wedding/pages/guests.php');
    exit;
}

$csrf = csrfToken();
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>建立帳號 · 婚禮管理系統</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@2.44.0/tabler-icons.min.css">
<link rel="stylesheet" href="/wedding/assets/css/main.css">
</head>
<body>
<div class="login-wrap">
  <div class="login-box" style="width:420px;max-width:100%">
    <h1>建立帳號</h1>
    <p>請填寫以下資料申請帳號，送出後將由管理者審核，審核通過並分配權限後即可登入系統。</p>

    <div id="form-alert"></div>

    <form id="reg-form" onsubmit="return false">
      <div class="form-group">
        <label>姓名</label>
        <input type="text" id="f-name" placeholder="請輸入真實姓名" oninput="clearErr('name')" autofocus>
        <div class="field-err" id="err-name"><i class="ti ti-alert-circle"></i> <span></span></div>
      </div>

      <div class="form-group">
        <label>帳號</label>
        <input type="text" id="f-account" placeholder="登入用帳號，之後無法修改" oninput="clearErr('account')">
        <div class="field-err" id="err-account"><i class="ti ti-alert-circle"></i> <span></span></div>
      </div>

      <div class="row2">
        <div class="form-group">
          <label>密碼</label>
          <input type="password" id="f-pw" placeholder="至少 8 個字元" oninput="clearErr('pw')">
          <div class="field-err" id="err-pw"><i class="ti ti-alert-circle"></i> <span></span></div>
        </div>
        <div class="form-group">
          <label>確認密碼</label>
          <input type="password" id="f-pw2" placeholder="再輸入一次" oninput="clearErr('pw2')">
          <div class="field-err" id="err-pw2"><i class="ti ti-alert-circle"></i> <span></span></div>
        </div>
      </div>

      <div class="form-group">
        <label>電子信箱</label>
        <input type="email" id="f-email" placeholder="example@mail.com" oninput="clearErr('email')">
        <div class="field-err" id="err-email"><i class="ti ti-alert-circle"></i> <span></span></div>
      </div>

      <div class="form-group">
        <label>電話</label>
        <input type="text" id="f-phone" placeholder="0912345678" inputmode="numeric" maxlength="10" oninput="clearErr('phone')">
        <div class="field-err" id="err-phone"><i class="ti ti-alert-circle"></i> <span></span></div>
        <div class="form-hint">請輸入 09 開頭的手機號碼，共 10 碼</div>
        <div class="form-hint">申請送出後，帳號將處於「待審核」狀態，需管理者通過並指派組別後才能登入</div>
      </div>

      <button class="btn btn-primary" style="width:100%;justify-content:center;padding:11px;margin-top:6px" onclick="submitReg()">
        <i class="ti ti-user-plus"></i> 送出申請
      </button>
    </form>

    <a class="back-link" href="/wedding/login.php">&larr; 返回登入頁</a>
  </div>
</div>

<div class="modal-overlay" id="modal-error">
  <div class="modal center">
    <div class="icon error"><i class="ti ti-circle-x"></i></div>
    <h3>申請未送出</h3>
    <p id="modal-error-text">部分欄位填寫有誤或已被註冊，請依欄位下方提示修正後再重新送出。</p>
    <button class="btn btn-primary" style="width:100%;justify-content:center" onclick="closeModal('modal-error')">我知道了</button>
  </div>
</div>

<div class="modal-overlay" id="modal-success">
  <div class="modal center">
    <div class="icon success"><i class="ti ti-circle-check"></i></div>
    <h3>申請已送出</h3>
    <p>你的帳號申請已成功送出，目前狀態為「待審核」。<br>請等待管理者審核並分配組別權限後，即可使用此帳號登入。</p>
    <button class="btn btn-primary" style="width:100%;justify-content:center" onclick="location.href='/wedding/login.php'">回登入頁</button>
  </div>
</div>

<script>
const CSRF = <?= json_encode($csrf) ?>;

function esc(s){ return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
function openModal(id){ document.getElementById(id).classList.add('open'); }
function closeModal(id){ document.getElementById(id).classList.remove('open'); }

function setFieldErr(field, msg){
  document.getElementById('f-' + field).classList.add('err');
  const e = document.getElementById('err-' + field);
  e.querySelector('span').textContent = msg;
  e.classList.add('show');
}
function clearErr(field){
  document.getElementById('f-' + field).classList.remove('err');
  document.getElementById('err-' + field).classList.remove('show');
}

async function submitReg(){
  ['name','account','pw','pw2','email','phone'].forEach(clearErr);
  document.getElementById('form-alert').innerHTML = '';

  const name    = document.getElementById('f-name').value.trim();
  const account = document.getElementById('f-account').value.trim();
  const pw      = document.getElementById('f-pw').value;
  const pw2     = document.getElementById('f-pw2').value;
  const email   = document.getElementById('f-email').value.trim();
  const phone   = document.getElementById('f-phone').value.trim();

  let hasErr = false;
  if (!name)    { setFieldErr('name', '請輸入姓名'); hasErr = true; }
  if (!account) { setFieldErr('account', '請輸入帳號'); hasErr = true; }
  if (!pw || pw.length < 8) { setFieldErr('pw', '密碼至少需要 8 個字元'); hasErr = true; }
  if (pw !== pw2) { setFieldErr('pw2', '兩次輸入的密碼不一致'); hasErr = true; }
  if (!email || email.indexOf('@') === -1) { setFieldErr('email', '請輸入有效的電子信箱'); hasErr = true; }
  const phoneClean = phone.replace(/[^0-9]/g, '');
  if (!/^09\d{8}$/.test(phoneClean)) { setFieldErr('phone', '請輸入正確的手機號碼（09 開頭，共 10 碼）'); hasErr = true; }

  if (hasErr) {
    document.getElementById('modal-error-text').textContent = '部分欄位填寫有誤，請依欄位下方提示修正後再重新送出。';
    openModal('modal-error');
    return;
  }

  const res = await fetch('/wedding/api/register.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': CSRF },
    body: new URLSearchParams({ csrf: CSRF, action: 'submit', name, account, password: pw, email, phone: phoneClean })
  });
  const data = await res.json();

  if (!data.ok) {
    if (data.errors) {
      const fieldMap = { name: 'name', account: 'account', password: 'pw', email: 'email', phone: 'phone' };
      Object.keys(data.errors).forEach(function(field){
        const target = fieldMap[field] || field;
        if (document.getElementById('f-' + target)) setFieldErr(target, data.errors[field]);
      });
      document.getElementById('modal-error-text').textContent = '部分欄位填寫有誤或已被註冊，請依欄位下方提示修正後再重新送出。';
    } else {
      document.getElementById('modal-error-text').textContent = data.error || '申請送出失敗，請稍後再試一次。';
    }
    openModal('modal-error');
    return;
  }

  openModal('modal-success');
}
</script>
</body>
</html>
