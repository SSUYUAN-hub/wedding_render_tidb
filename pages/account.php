<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requireAdmin();
$pageTitle = '帳號管理';
$pageStyles = ['admin-lists.css'];
$db  = getDB();
require_once __DIR__ . '/../includes/layout.php';
?>

<div class="topbar admin-topbar">
  <h2>帳號管理</h2><button type="button" class="btn btn-primary admin-mobile-only" id="account-mobile-add">＋ 新增帳號</button>
</div>

<div class="content accounts-content">
  <div class="tabs">
    <button class="tab-btn active" id="tab-btn-accounts" onclick="switchTab('accounts')">帳號列表</button>
    <button class="tab-btn" id="tab-btn-perms" onclick="switchTab('perms')">組別與權限設定</button>
    <button class="tab-btn" id="tab-btn-pending" onclick="switchTab('pending')">
      待審核帳號 <span class="tab-badge" id="pending-badge" style="display:none">0</span>
    </button>
  </div>

  <!-- 帳號列表 -->
  <div id="tab-accounts">
    <div class="card">
      <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
        <span id="account-count"></span>
        <button class="btn btn-primary btn-sm" onclick="openAccountModal()"><i class="ti ti-user-plus"></i> 新增帳號</button>
      </div>
      <table class="account-desktop-table">
        <thead>
          <tr><th>帳號</th><th>姓名</th><th>職稱</th><th>組別</th><th style="text-align:center">操作</th></tr>
        </thead>
        <tbody id="account-tbody"></tbody>
      </table><table class="accounts-mobile-table"><thead><tr><th>姓名／職稱</th><th>組別</th><th>操作</th></tr></thead><tbody id="account-mobile-rows"></tbody></table>
    </div>
  </div>

  <!-- 組別與權限設定 -->
  <div id="tab-perms" style="display:none">
    <div class="perm-card">
      <div class="perm-card-header">
        <h3>組別列表</h3>
      </div>
      <div class="add-group-row">
        <input type="text" id="new-group-name" placeholder="輸入新組別名稱，例：接待組">
        <button class="btn btn-primary btn-sm" onclick="addGroup()"><i class="ti ti-plus"></i> 新增組別</button>
      </div>
      <div class="perm-desktop-wrapper" style="overflow-x:auto">
        <table class="perm-table" id="perm-table"></table>
      </div>
      <div class="accounts-mobile-permissions" id="accounts-mobile-permissions"></div>
      <div class="form-hint" style="margin-top:10px">勾選某組別可以使用的功能，變更會立即儲存；組別名稱可以直接點擊修改；「帳號管理」僅最高權限可以使用，其他組別無法勾選。未勾「編輯權限」的組別只能查看，不能修改或刪除資料，座位安排也只能查看、無法移入或移出賓客。</div>
    </div>
  </div>

  <!-- 待審核帳號 -->
  <div id="tab-pending" style="display:none">
    <div class="card">
      <table class="account-desktop-table">
        <thead>
          <tr><th>姓名</th><th>帳號</th><th>電子信箱</th><th>電話</th><th>申請時間</th><th style="text-align:center">操作</th></tr>
        </thead>
        <tbody id="pending-tbody"></tbody>
      </table><table class="accounts-mobile-table" id="pending-mobile-table"><thead><tr><th>姓名</th><th>申請時間</th><th>操作</th></tr></thead><tbody id="pending-mobile-rows"></tbody></table>
      <div class="empty-state" id="pending-empty" style="display:none">
        <i class="ti ti-inbox"></i>
        目前沒有待審核的帳號申請
      </div>
    </div>
  </div>
</div>

<!-- 新增/編輯帳號 Modal -->
<div class="modal-overlay" id="modal-account">
  <div class="modal">
    <h3 id="account-modal-title">新增帳號</h3>
    <div id="account-modal-alert"></div>
    <input type="hidden" id="a-editing-id">
    <div class="form-group">
      <label>帳號</label>
      <input type="text" id="a-account" placeholder="登入用帳號" maxlength="50">
      <div class="form-hint" id="a-account-hint" style="display:none">預設管理帳號 admin 不能修改</div>
    </div>
    <div class="form-group" id="a-password-group">
      <label id="a-password-label">初始密碼</label>
      <input type="password" id="a-password" placeholder="設定登入密碼">
    </div>
    <div class="form-group">
      <label>姓名</label>
      <input type="text" id="a-name" placeholder="真實姓名">
    </div>
    <div class="form-group">
      <label>職稱</label>
      <input type="text" id="a-title" placeholder="例：禮金組長、接待組員">
      <div class="form-hint">職稱只是顯示用的稱呼，實際功能權限由下方「組別」決定</div>
    </div>
    <div class="form-group">
      <label>組別</label>
      <select id="a-group"></select>
    </div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-account')">取消</button>
      <button class="btn btn-primary" onclick="saveAccount()">儲存</button>
    </div>
  </div>
</div>

<!-- G11-1：修改登入帳號前確認 -->
<div class="modal-overlay" id="modal-account-confirm" style="z-index:120">
  <div class="modal" style="width:360px">
    <h3>確定要修改登入帳號嗎？</h3>
    <div class="acc-change-grid">
      <span class="acc-change-label">原本</span><span id="acc-confirm-old"></span>
      <span class="acc-change-label">修改後</span><strong id="acc-confirm-new"></strong>
    </div>
    <div class="form-hint">對方之後要用新帳號登入，請記得通知他。</div>
    <div class="modal-footer">
      <button class="btn" id="acc-confirm-no">取消</button>
      <button class="btn btn-primary" id="acc-confirm-yes">確定修改</button>
    </div>
  </div>
</div>

<!-- 開啟頁面時的新申請提醒 -->
<div class="modal-overlay" id="modal-notify">
  <div class="modal center">
    <div class="icon"><i class="ti ti-bell-ringing"></i></div>
    <h3>有新的帳號申請待審核</h3>
    <div class="notify-list" id="notify-list"></div>
    <p style="margin-bottom:14px">審核通過並分配組別後，該帳號才能登入系統。</p>
    <button class="btn btn-primary" style="width:100%;justify-content:center" onclick="goToPendingFromNotify()"><i class="ti ti-eye"></i> 前往查看</button>
  </div>
</div>

<!-- 審核通過：選擇組別 -->
<div class="modal-overlay" id="modal-approve">
  <div class="modal">
    <h3 style="margin-bottom:4px">審核通過</h3>
    <p id="approve-name" class="sub" style="margin-bottom:0"></p>
    <div class="form-group" style="margin-top:16px">
      <label>分配組別</label>
      <select id="approve-group"></select>
    </div>
    <div class="form-group">
      <label>職稱（選填）</label>
      <input type="text" id="approve-title" placeholder="例如：接待組組員">
    </div>
    <div id="approve-alert"></div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-approve')">取消</button>
      <button class="btn btn-primary" onclick="confirmApprove()"><i class="ti ti-check"></i> 確認啟用</button>
    </div>
  </div>
</div>

<!-- 拒絕確認 -->
<div class="modal-overlay" id="modal-reject">
  <div class="modal center">
    <div class="icon error"><i class="ti ti-alert-triangle"></i></div>
    <h3>確定要拒絕這筆申請？</h3>
    <p id="reject-name">此操作會刪除這筆註冊申請，無法復原。</p>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-reject')">取消</button>
      <button class="btn btn-danger" onclick="confirmReject()"><i class="ti ti-trash"></i> 確定拒絕</button>
    </div>
  </div>
</div>

<script>
const CSRF = <?= json_encode(csrfToken()) ?>;
const ME   = <?= json_encode(currentUser()) ?>;

const MODULES = [
  { key: 'guests',  label: '賓客管理' },
  { key: 'rsvp',    label: 'RSVP 邀請' },
  { key: 'seats',   label: '座位安排' },
  { key: 'checkin', label: '現場報到' },
  { key: 'gift',    label: '禮金登記' },
  { key: 'cakes',   label: '喜餅管理' },
  { key: 'budget',  label: '預算追蹤' },
  { key: 'account', label: '帳號管理' }
];
// 編輯權限：獨立於模組之外，沒開的話該組別在有權限的模組裡只能查詢／查看詳細資料，
// 新增不受影響，但不能編輯或刪除既有資料
const EDIT_MODULE = { key: 'edit', label: '編輯權限' };

let groups   = [];
let accounts = [];
let pendingList  = [];
let actingId = null;
let notifiedThisLoad = false;

function esc(s){ return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
function escQ(s){ return esc(s).replace(/"/g,'&quot;').replace(/'/g,'&#39;'); }   // 2026-10-19（D3-F3）：放進 HTML 屬性時連引號一起跳脫
function groupById(id){ return groups.find(function(g){ return g.id == id; }); }
function openModal(id){ document.getElementById(id).classList.add('open'); }

function switchTab(tab){
  document.getElementById('tab-accounts').style.display = tab === 'accounts' ? '' : 'none';
  document.getElementById('tab-perms').style.display     = tab === 'perms'    ? '' : 'none';
  document.getElementById('tab-pending').style.display   = tab === 'pending'  ? '' : 'none';
  document.getElementById('tab-btn-accounts').classList.toggle('active', tab === 'accounts');
  document.getElementById('tab-btn-perms').classList.toggle('active', tab === 'perms');
  document.getElementById('tab-btn-pending').classList.toggle('active', tab === 'pending');
}

async function loadAll(){
  const [gRes, aRes, pRes] = await Promise.all([
    fetch('/wedding/api/groups.php'),
    fetch('/wedding/api/accounts.php'),
    fetch('/wedding/api/accounts.php?pending=1')
  ]);
  const gData = await gRes.json();
  const aData = await aRes.json();
  const pData = await pRes.json();
  if (gData.ok) groups = gData.data;
  if (aData.ok) accounts = aData.data;
  if (pData.ok) pendingList = pData.data;
  renderAccounts();
  renderPermTable();
  renderPending();

  if (!notifiedThisLoad && pendingList.length > 0) {
    notifiedThisLoad = true;
    document.getElementById('notify-list').innerHTML = pendingList.map(function(p){
      return '<div>👤 <b>' + esc(p.name) + '</b>（帳號：' + esc(p.account) + '）</div>';
    }).join('');
    openModal('modal-notify');
  }
}

function goToPendingFromNotify(){
  closeModal('modal-notify');
  switchTab('pending');
}

// ---- 待審核帳號 ----
function renderPending(){
  const badge = document.getElementById('pending-badge');
  const empty = document.getElementById('pending-empty');
  const table = document.querySelector('#tab-pending table');

  if (pendingList.length === 0) {
    badge.style.display = 'none';
    table.style.display = 'none';
    empty.style.display = '';
    return;
  }
  badge.style.display = '';
  badge.textContent = pendingList.length;
  table.style.display = '';
  empty.style.display = 'none';

  document.getElementById('pending-tbody').innerHTML = pendingList.map(function(p){
    return '<tr>' +
      '<td>' + esc(p.name) + '</td>' +
      '<td>' + esc(p.account) + '</td>' +
      '<td>' + esc(p.email) + '</td>' +
      '<td>' + esc(p.phone) + '</td>' +
      '<td class="sub">' + esc(p.created_at) + '</td>' +
      '<td style="text-align:center;vertical-align:middle"><div style="display:flex;gap:6px;justify-content:center">' +
        '<button class="btn btn-primary btn-sm" onclick="openApprove(' + p.id + ')"><i class="ti ti-check"></i> 審核通過</button>' +
        '<button class="btn btn-danger btn-sm" onclick="openReject(' + p.id + ')"><i class="ti ti-x"></i> 拒絕</button>' +
      '</div></td>' +
    '</tr>';
  }).join('');
}

function openApprove(id){
  actingId = id;
  const p = pendingList.find(function(x){ return x.id === id; });
  document.getElementById('approve-name').innerHTML = '為 <b>' + esc(p.name) + '</b>（' + esc(p.account) + '）分配組別後即可啟用';
  document.getElementById('approve-group').innerHTML = groups.map(function(g){
    return '<option value="' + g.id + '">' + esc(g.name) + '</option>';
  }).join('');
  document.getElementById('approve-title').value = '';
  document.getElementById('approve-alert').innerHTML = '';
  openModal('modal-approve');
}

async function confirmApprove(){
  const groupId = document.getElementById('approve-group').value;
  const title   = document.getElementById('approve-title').value.trim();
  const alertBox = document.getElementById('approve-alert');
  alertBox.innerHTML = '';
  if (!groupId) { alertBox.innerHTML = '<div class="alert alert-error">請選擇要分配的組別</div>'; return; }

  const res = await fetch('/wedding/api/accounts.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ csrf: CSRF, action: 'approve', id: actingId, group_id: groupId, title })
  });
  const data = await res.json();
  if (!data.ok) { alertBox.innerHTML = '<div class="alert alert-error">' + esc(data.error) + '</div>'; return; }

  closeModal('modal-approve');
  loadAll();
}

function openReject(id){
  actingId = id;
  const p = pendingList.find(function(x){ return x.id === id; });
  document.getElementById('reject-name').innerHTML = '確定要拒絕 <b>' + esc(p.name) + '</b>（' + esc(p.account) + '） 的申請嗎？此操作會刪除這筆註冊申請，無法復原。';
  openModal('modal-reject');
}

async function confirmReject(){
  const res = await fetch('/wedding/api/accounts.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ csrf: CSRF, action: 'reject', id: actingId })
  });
  const data = await res.json();
  if (!data.ok) { alert(data.error); return; }

  closeModal('modal-reject');
  loadAll();
}

// ---- 帳號列表 ----
function renderAccounts(){
  document.getElementById('account-count').textContent = '共 ' + accounts.length + ' 個帳號';
  document.getElementById('account-tbody').innerHTML = accounts.map(function(a){
    const groupBadge = a.is_locked == 1
      ? '<span class="badge badge-purple">' + esc(a.group_name) + '</span>'
      : '<span class="badge badge-gray">' + esc(a.group_name || '未設定') + '</span>';
    const isSelf = a.id == ME.id;
    const delDisabled = (a.is_locked == 1 || isSelf) ? 'disabled' : '';
    const delTitle = a.is_locked == 1 ? '最高權限帳號無法刪除' : (isSelf ? '無法刪除自己的帳號' : '刪除');
    return '<tr>' +
      '<td><div class="name">' + esc(a.account) + (isSelf ? ' <span class="sub">（我）</span>' : '') + '</div></td>' +
      '<td>' + esc(a.name) + '</td>' +
      '<td>' + esc(a.title) + '</td>' +
      '<td>' + groupBadge + '</td>' +
      '<td style="text-align:center;vertical-align:middle"><div style="display:flex;gap:6px;justify-content:center">' +
        '<button class="btn btn-sm" onclick="openAccountModal(' + a.id + ')"><i class="ti ti-edit"></i> 編輯</button>' +
        '<button class="btn btn-sm btn-danger" ' + delDisabled + ' title="' + delTitle + '" onclick="deleteAccount(' + a.id + ')"><i class="ti ti-trash"></i> 刪除</button>' +
      '</div></td>' +
    '</tr>';
  }).join('');
}

function openAccountModal(id){
  document.getElementById('account-modal-alert').innerHTML = '';
  document.getElementById('a-group').innerHTML = groups.map(function(g){
    return '<option value="' + g.id + '">' + esc(g.name) + '</option>';
  }).join('');

  if (id) {
    const a = accounts.find(function(x){ return x.id == id; });
    const isSelf = a.id == ME.id;
    document.getElementById('account-modal-title').textContent = '編輯帳號';
    document.getElementById('a-editing-id').value = id;
    // G11-1：最高權限可修改所有人的登入帳號，只有預設管理帳號 admin 維持鎖定
    const accLocked = String(a.account).toLowerCase() === 'admin';
    document.getElementById('a-account').value = a.account;
    document.getElementById('a-account').dataset.orig = a.account;
    document.getElementById('a-account').disabled = accLocked;
    document.getElementById('a-account-hint').style.display = accLocked ? '' : 'none';
    document.getElementById('a-password-label').textContent = '新密碼（留空則不修改）';
    document.getElementById('a-password').value = '';
    document.getElementById('a-password').placeholder = '留空表示不修改密碼';
    document.getElementById('a-name').value = a.name;
    document.getElementById('a-title').value = a.title;
    document.getElementById('a-group').value = a.group_id;
    document.getElementById('a-group').disabled = isSelf; // 不能改自己的組別，避免自己把自己降級
  } else {
    document.getElementById('account-modal-title').textContent = '新增帳號';
    document.getElementById('a-editing-id').value = '';
    document.getElementById('a-account').value = '';
    document.getElementById('a-account').dataset.orig = '';
    document.getElementById('a-account').disabled = false;
    document.getElementById('a-account-hint').style.display = 'none';
    document.getElementById('a-password-label').textContent = '初始密碼';
    document.getElementById('a-password').value = '';
    document.getElementById('a-password').placeholder = '設定登入密碼';
    document.getElementById('a-name').value = '';
    document.getElementById('a-title').value = '';
    document.getElementById('a-group').disabled = false;
  }
  document.getElementById('modal-account').classList.add('open');
}

function closeModal(id){ document.getElementById(id).classList.remove('open'); }

function confirmAccountChange(oldAcc, newAcc){
  document.getElementById('acc-confirm-old').textContent = oldAcc;
  document.getElementById('acc-confirm-new').textContent = newAcc;
  return new Promise(function(resolve){
    const yes = document.getElementById('acc-confirm-yes'), no = document.getElementById('acc-confirm-no');
    const done = function(v){ yes.onclick = no.onclick = null; closeModal('modal-account-confirm'); resolve(v); };
    yes.onclick = function(){ done(true); };
    no.onclick = function(){ done(false); };
    document.getElementById('modal-account-confirm').classList.add('open');
  });
}

async function saveAccount(){
  const editingId = document.getElementById('a-editing-id').value;
  const account = document.getElementById('a-account').value.trim();
  const name    = document.getElementById('a-name').value.trim();
  const title   = document.getElementById('a-title').value.trim();
  const groupId = document.getElementById('a-group').value;
  const pw      = document.getElementById('a-password').value;
  const alertBox = document.getElementById('account-modal-alert');
  alertBox.innerHTML = '';

  if (!name) { alertBox.innerHTML = '<div class="alert alert-error">請輸入姓名</div>'; return; }

  const payload = editingId
    ? { csrf: CSRF, action: 'update', id: editingId, name, title, group_id: groupId, password: pw }
    : { csrf: CSRF, action: 'create', account, password: pw, name, title, group_id: groupId };

  if (!account && (!editingId || !document.getElementById('a-account').disabled)) { alertBox.innerHTML = '<div class="alert alert-error">請輸入帳號</div>'; return; }

  // G11-1：帳號有改時，儲存前先確認
  const origAccount = document.getElementById('a-account').dataset.orig || '';
  if (editingId && !document.getElementById('a-account').disabled && account !== origAccount) {
    if (!(await confirmAccountChange(origAccount, account))) return;
    payload.account = account;
  }

  const res = await fetch('/wedding/api/accounts.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify(payload)
  });
  if (res.status === 401) { location.href = '/wedding/login.php'; return; }        // 鎖定驗證失敗：登入已失效
  const data = await res.json();
  if (!data.ok) { alertBox.innerHTML = '<div class="alert alert-error">' + esc(data.error) + '</div>'; return; }
  if (data.data && data.data.relogin) {                                             // 已更新但 Session 切換失敗
    alert(data.data.message || '資料已更新，請重新登入');
    location.href = '/wedding/login.php';
    return;
  }

  closeModal('modal-account');
  loadAll();
}

async function deleteAccount(id){
  const a = accounts.find(function(x){ return x.id == id; });
  if (!confirm('確定要刪除帳號「' + a.account + '」嗎？')) return;

  const res = await fetch('/wedding/api/accounts.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ csrf: CSRF, action: 'delete', id })
  });
  const data = await res.json();
  if (!data.ok) { alert(data.error); return; }
  loadAll();
}

// ---- 組別與權限 ----
function renderPermTable(){
  const head = '<thead><tr><th>組別</th>' + MODULES.map(function(m){ return '<th>' + m.label + '</th>'; }).join('') +
    '<th class="perm-col-edit">' + EDIT_MODULE.label + '</th><th></th></tr></thead>';
  const body = '<tbody>' + groups.map(function(g){
    const cells = MODULES.map(function(m){
      const lockedCell = g.is_locked == 1 || (m.key === 'account' && g.is_locked != 1);
      const checked = (g.permissions[m.key] || (g.is_locked == 1 && m.key === 'cakes')) ? 'checked' : '';
      const disabledAttr = lockedCell ? 'disabled' : '';
      return '<td><input type="checkbox" class="perm-check" ' + checked + ' ' + disabledAttr +
        ' onchange="togglePerm(' + g.id + ',\'' + m.key + '\',this)"></td>';
    }).join('');
    // 編輯權限欄位：最高權限組別固定勾選、鎖定；其他組別可自由切換
    const editChecked  = (g.is_locked == 1 || g.permissions[EDIT_MODULE.key]) ? 'checked' : '';
    const editDisabled = g.is_locked == 1 ? 'disabled' : '';
    const editCell = '<td class="perm-col-edit"><input type="checkbox" class="perm-check" ' + editChecked + ' ' + editDisabled +
      ' onchange="togglePerm(' + g.id + ',\'' + EDIT_MODULE.key + '\',this)"></td>';
    const nameCell = g.is_locked == 1
      ? '<div class="perm-group-cell">' + esc(g.name) +
        '<span class="perm-lock" title="固定組別，無法刪除或改名">&#128274;</span>' +
        '<span class="saved-flag" id="saved-' + g.id + '">已儲存</span></div>'
      : '<div class="perm-group-cell"><input type="text" class="group-name-input" value="' + escQ(g.name) + '" ' +
        'onchange="renameGroup(' + g.id + ', this)" title="點擊可修改組別名稱">' +
        '<span class="saved-flag" id="saved-' + g.id + '">已儲存</span></div>';
    const delBtn = '<button class="del-group-btn" ' + (g.is_locked == 1 ? 'disabled' : '') +
      ' onclick="deleteGroup(' + g.id + ')" title="刪除組別"><i class="ti ti-trash"></i></button>';
    return '<tr><td>' + nameCell + '</td>' + cells + editCell + '<td>' + delBtn + '</td></tr>';
  }).join('') + '</tbody>';
  document.getElementById('perm-table').innerHTML = head + body;
}

function flashSaved(groupId){
  const flag = document.getElementById('saved-' + groupId);
  if (!flag) return;
  flag.classList.add('show');
  clearTimeout(flag._t);
  flag._t = setTimeout(function(){ flag.classList.remove('show'); }, 1200);
}

async function togglePerm(groupId, moduleKey, checkbox){
  const res = await fetch('/wedding/api/groups.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ csrf: CSRF, action: 'toggle_permission', id: groupId, module: moduleKey, allowed: checkbox.checked })
  });
  const data = await res.json();
  if (!data.ok) { alert(data.error); checkbox.checked = !checkbox.checked; return; }
  const g = groupById(groupId);
  g.permissions[moduleKey] = checkbox.checked ? 1 : 0;
  flashSaved(groupId);
}

async function renameGroup(groupId, input){
  const name = input.value.trim();
  if (!name) { alert('組別名稱不能是空白'); input.value = groupById(groupId).name; return; }

  const res = await fetch('/wedding/api/groups.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ csrf: CSRF, action: 'rename', id: groupId, name })
  });
  const data = await res.json();
  if (!data.ok) { alert(data.error); input.value = groupById(groupId).name; return; }

  groupById(groupId).name = name;
  renderAccounts();
  flashSaved(groupId);
}

async function addGroup(){
  const input = document.getElementById('new-group-name');
  const name = input.value.trim();
  if (!name) { alert('請輸入組別名稱'); return; }

  const res = await fetch('/wedding/api/groups.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ csrf: CSRF, action: 'create', name })
  });
  const data = await res.json();
  if (!data.ok) { alert(data.error); return; }

  input.value = '';
  loadAll();
}

async function deleteGroup(groupId){
  if (!confirm('確定要刪除這個組別嗎？')) return;

  const res = await fetch('/wedding/api/groups.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ csrf: CSRF, action: 'delete', id: groupId })
  });
  const data = await res.json();
  if (!data.ok) { alert(data.error); return; }
  loadAll();
}

</script>
<dialog id="account-mobile-dialog" class="admin-list-dialog" aria-labelledby="account-mobile-title"><h3 id="account-mobile-title" tabindex="-1" autofocus></h3><div id="account-mobile-body"></div><div class="admin-dialog-actions" id="account-mobile-actions"></div></dialog>
<script src="/wedding/assets/js/accounts-mobile.js?v=<?= filemtime(__DIR__ . '/../assets/js/accounts-mobile.js') ?>"></script>
</div></div>
</body></html>
