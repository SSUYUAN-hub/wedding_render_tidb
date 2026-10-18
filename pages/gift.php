<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermission('gift');
$pageTitle = '禮金登記';
$db  = getDB();
$wid = currentWeddingId();

$s = $db->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS total, COALESCE(MAX(amount),0) AS max FROM gift_records WHERE wedding_id=?");
$s->execute([$wid]);
$s = $s->fetch();
$avg = $s['cnt'] > 0 ? round($s['total'] / $s['cnt']) : 0;

require_once __DIR__ . '/../includes/layout.php';
?>

<div class="topbar">
  <h2>禮金登記</h2>
  <button class="btn btn-primary" onclick="openModal('modal-add')"><i class="ti ti-plus"></i> 登記禮金</button>
</div>

<div class="content">
  <div class="stats-row">
    <div class="stat-card"><div class="stat-label">總禮金</div><div class="stat-value" id="g-total">$<?= number_format($s['total']) ?></div></div>
    <div class="stat-card"><div class="stat-label">筆數</div><div class="stat-value" id="g-cnt"><?= $s['cnt'] ?></div><div class="stat-sub">筆</div></div>
    <div class="stat-card"><div class="stat-label">平均</div><div class="stat-value" id="g-avg">$<?= number_format($avg) ?></div></div>
    <div class="stat-card"><div class="stat-label">最高</div><div class="stat-value" id="g-max">$<?= number_format($s['max']) ?></div></div>
  </div>

  <div class="card">
    <div class="search-bar">
      <i class="ti ti-search" style="color:#8A7D6A"></i>
      <input type="text" id="q" placeholder="搜尋姓名..." oninput="loadGifts()">
      <?php if (hasEditPermission()): ?>
      <button class="select-toggle" id="select-toggle-btn" onclick="toggleSelectMode()"><i class="ti ti-checklist"></i> 多選</button>
      <?php endif; ?>
    </div>
    <table>
      <thead><tr id="gift-thead-row"><th style="text-align:center">賓客</th><th class="col-secondary" style="text-align:center">關係</th><th style="text-align:center">金額</th><th class="col-secondary" style="text-align:center">方式</th><th class="col-secondary">備註</th><th style="text-align:center">操作</th></tr></thead>
      <tbody id="gift-tbody"></tbody>
    </table>
  </div>
</div>

<div class="bulkbar" id="bulk-bar" style="display:none">
  <span>已選取 <b id="bulk-count">0</b> 筆</span>
  <button class="btn-link" onclick="toggleSelectAll()">全選本頁</button>
  <button class="btn-del" onclick="bulkDeleteGifts()"><i class="ti ti-trash"></i> 刪除已選取</button>
  <button class="btn-link" onclick="exitSelectMode()">取消</button>
</div>

<div class="modal-overlay" id="modal-add">
  <div class="modal">
    <h3>登記禮金</h3>
    <div class="form-group"><label>賓客姓名 *</label><input type="text" id="a-name" placeholder="請輸入姓名"></div>
    <div class="form-group"><label>關係</label>
      <select id="a-rel">
        <option value="">請選擇</option>
        <option value="男方親友">男方親友</option>
        <option value="女方親友">女方親友</option>
      </select>
    </div>
    <div class="form-group"><label>金額（NTD）*</label><input type="number" id="a-amt" placeholder="例：3000" min="0"></div>
    <div class="form-group"><label>方式</label>
      <select id="a-method">
        <option value="cash">現金</option>
        <option value="envelope">紅包</option>
        <option value="transfer">轉帳</option>
        <option value="other">其他</option>
      </select>
    </div>
    <div class="form-group"><label>備註</label><input type="text" id="a-note" placeholder="選填"></div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-add')">取消</button>
      <button class="btn btn-primary" onclick="saveGift()">儲存</button>
    </div>
  </div>
</div>

<script>
const CSRF = <?= json_encode(csrfToken()) ?>;
const CAN_EDIT = <?= json_encode(hasEditPermission()) ?>;
const methodLabel = {cash:'現金', envelope:'紅包', transfer:'轉帳', other:'其他'};
const avatarColors = [['#E1F5EE','#3B6D11'],['#F3E9D4','#7A6547'],['#FAEEDA','#854F0B'],['#FBEAF0','#993556'],['#E6F1FB','#185FA5']];
function esc(s){ return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

let selectMode = false;
let selectedIds = new Set();
let lastGiftIds = [];

function toggleSelectMode() {
  selectMode = !selectMode;
  selectedIds.clear();
  document.getElementById('select-toggle-btn').classList.toggle('active', selectMode);
  loadGifts();
}

function exitSelectMode() {
  selectMode = false;
  selectedIds.clear();
  document.getElementById('select-toggle-btn').classList.remove('active');
  loadGifts();
}

function toggleRowSelect(id, cb) {
  if (cb.checked) selectedIds.add(id); else selectedIds.delete(id);
  cb.closest('tr').classList.toggle('row-selected', cb.checked);
  updateBulkBar();
}

function toggleSelectAll() {
  const allSelected = lastGiftIds.length > 0 && lastGiftIds.every(id => selectedIds.has(id));
  if (allSelected) selectedIds.clear();
  else lastGiftIds.forEach(id => selectedIds.add(id));
  loadGifts();
}

function updateBulkBar() {
  const bar = document.getElementById('bulk-bar');
  document.getElementById('bulk-count').textContent = selectedIds.size;
  bar.style.display = selectedIds.size > 0 ? 'flex' : 'none';
}

async function bulkDeleteGifts() {
  if (!selectedIds.size) return;
  if (!confirm(`確定要刪除這 ${selectedIds.size} 筆禮金記錄嗎？此操作無法復原。`)) return;
  const res = await fetch('/wedding/api/gift.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},body:JSON.stringify({csrf:CSRF,action:'bulk_delete',ids:Array.from(selectedIds)})});
  const r = await res.json();
  if (r.ok) { exitSelectMode(); } else alert(r.error);
}

async function loadGifts() {
  const q = document.getElementById('q').value;
  const res = await fetch(`/wedding/api/gift.php?q=${encodeURIComponent(q)}`);
  const data = await res.json();
  if (!data.ok) return;
  const tbody = document.getElementById('gift-tbody');
  const colspan = selectMode ? 7 : 6;
  const theadRow = document.getElementById('gift-thead-row');
  const existingChk = theadRow.querySelector('.bulk-chk-th');
  if (selectMode && !existingChk) {
    const th = document.createElement('th');
    th.className = 'bulk-chk-th';
    th.style.width = '34px';
    th.innerHTML = '<input type="checkbox" class="bulk-chk" onclick="toggleSelectAll()">';
    theadRow.insertBefore(th, theadRow.firstChild);
  } else if (!selectMode && existingChk) {
    existingChk.remove();
  }
  lastGiftIds = data.data.map(g => g.id);
  if (!data.data.length) { tbody.innerHTML=`<tr><td colspan="${colspan}" style="text-align:center;color:#8A7D6A;padding:24px">尚無禮金記錄</td></tr>`; updateBulkBar(); return; }
  tbody.innerHTML = data.data.map((g,i)=>{
    const [bg,fg] = avatarColors[i%5];
    const selected = selectedIds.has(g.id);
    const pairs = {
      '關係': esc(g.relation||'—'),
      '方式': '<span class="badge badge-gray">' + (methodLabel[g.method]||g.method) + '</span>',
      '備註': esc(g.note||'—')
    };
    return `<tr${selected ? ' class="row-selected"' : ''}>
      ${selectMode ? `<td style="text-align:center"><input type="checkbox" class="bulk-chk" ${selected ? 'checked' : ''} onchange="toggleRowSelect(${g.id}, this)"></td>` : ''}
      <td style="text-align:center"><div style="display:flex;align-items:center;justify-content:center;gap:10px">
        <div class="avatar" style="background:${bg};color:${fg}">${esc(g.guest_name[0])}</div>
        ${esc(g.guest_name)}
      </div></td>
      <td class="col-secondary" style="text-align:center;color:#8A7D6A">${esc(g.relation||'—')}</td>
      <td style="text-align:center"><strong style="font-weight:500">$${Number(g.amount).toLocaleString()}</strong></td>
      <td class="col-secondary" style="text-align:center"><span class="badge badge-gray">${methodLabel[g.method]||g.method}</span></td>
      <td class="col-secondary col-note" style="color:#8A7D6A;font-size:12px">${esc(g.note||'—')}</td>
      <td style="text-align:center;vertical-align:middle"><div style="display:flex;gap:6px;flex-wrap:wrap;justify-content:center">
        <button class="btn btn-sm" data-detail="${escAttr(JSON.stringify(pairs))}" data-title="${escAttr(g.guest_name)}" onclick="showDetailModal(this)">詳細</button>
        ${CAN_EDIT ? `<button class="btn btn-sm btn-danger" onclick="delGift(${g.id})">刪除</button>` : ''}
      </div></td>
    </tr>`;
  }).join('');
  updateBulkBar();

  // 更新統計
  const total = data.data.reduce((s,g)=>s+Number(g.amount),0);
  const max   = Math.max(...data.data.map(g=>Number(g.amount)));
  document.getElementById('g-total').textContent = '$'+total.toLocaleString();
  document.getElementById('g-cnt').textContent   = data.data.length;
  document.getElementById('g-avg').textContent   = '$'+(data.data.length?Math.round(total/data.data.length).toLocaleString():0);
  document.getElementById('g-max').textContent   = '$'+max.toLocaleString();
}

async function saveGift() {
  const name = document.getElementById('a-name').value.trim();
  const amt  = parseInt(document.getElementById('a-amt').value);
  if (!name||!amt) { alert('請填寫姓名與金額'); return; }
  const res = await fetch('/wedding/api/gift.php',{
    method:'POST',
    headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},
    body: JSON.stringify({csrf:CSRF,action:'create',guest_name:name,relation:document.getElementById('a-rel').value,amount:amt,method:document.getElementById('a-method').value,note:document.getElementById('a-note').value})
  });
  const r = await res.json();
  if (r.ok) { closeModal('modal-add'); loadGifts(); ['a-name','a-rel','a-amt','a-note'].forEach(id=>document.getElementById(id).value=''); }
  else alert(r.error);
}

async function delGift(id) {
  if (!confirm('確定刪除？')) return;
  const res = await fetch('/wedding/api/gift.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},body:JSON.stringify({csrf:CSRF,action:'delete',id})});
  const r = await res.json();
  if (r.ok) loadGifts(); else alert(r.error);
}

function openModal(id){ document.getElementById(id).classList.add('open'); }
function closeModal(id){ document.getElementById(id).classList.remove('open'); }
loadGifts();
</script>
</div></div>
</body></html>
