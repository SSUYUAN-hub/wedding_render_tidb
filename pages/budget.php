<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermission('budget');
$pageTitle = '預算追蹤';
$db  = getDB();
$wid = currentWeddingId();

$w = $db->prepare("SELECT total_budget FROM weddings WHERE id=?");
$w->execute([$wid]);
$w = $w->fetch();
$totalBudget = (int)$w['total_budget'];

require_once __DIR__ . '/../includes/layout.php';
?>

<div class="topbar">
  <h2>預算追蹤</h2>
  <button class="btn btn-primary" onclick="openModal('modal-add')"><i class="ti ti-plus"></i> 新增項目</button>
</div>

<div class="content">
  <div class="stats-row">
    <div class="stat-card"<?= hasEditPermission() ? ' style="cursor:pointer" onclick="openTotalBudgetEdit()" title="點擊修改總預算"' : '' ?>>
      <div class="stat-label">總預算<?= hasEditPermission() ? ' <i class="ti ti-pencil" style="font-size:11px;color:#8A7D6A"></i>' : '' ?></div>
      <div class="stat-value" id="b-budget">$<?= number_format($totalBudget) ?></div>
    </div>
    <div class="stat-card"><div class="stat-label">已付</div><div class="stat-value" id="b-paid" style="color:#B23A22">$0</div></div>
    <div class="stat-card"><div class="stat-label">待付</div><div class="stat-value" id="b-remaining" style="color:#854F0B">$0</div></div>
    <div class="stat-card"><div class="stat-label">剩餘預算</div><div class="stat-value" id="b-left" style="color:#3B6D11">$0</div></div>
  </div>

  <div class="card">
    <div class="card-header">
      <h3>分類明細</h3>
      <?php if (hasEditPermission()): ?>
      <button class="select-toggle" id="select-toggle-btn" onclick="toggleSelectMode()"><i class="ti ti-checklist"></i> 多選</button>
      <?php endif; ?>
    </div>
    <div id="budget-list"></div>
  </div>
</div>

<div class="bulkbar" id="bulk-bar" style="display:none">
  <span>已選取 <b id="bulk-count">0</b> 筆</span>
  <button class="btn-link" onclick="toggleSelectAll()">全選本頁</button>
  <button class="btn-del" onclick="bulkDeleteBudget()"><i class="ti ti-trash"></i> 刪除已選取</button>
  <button class="btn-link" onclick="exitSelectMode()">取消</button>
</div>

<div class="modal-overlay" id="modal-view-note">
  <div class="modal">
    <h3 id="vn-title">備註內容</h3>
    <div id="vn-body" style="white-space:pre-wrap;font-size:13px;color:#74695C;line-height:1.7;max-height:300px;overflow-y:auto;padding:10px 12px;background:#F8F4EC;border-radius:8px"></div>
    <div class="modal-footer"><button class="btn" onclick="closeModal('modal-view-note')">關閉</button></div>
  </div>
</div>

<div class="modal-overlay" id="modal-total">
  <div class="modal">
    <h3>修改總預算</h3>
    <div class="form-group"><label>總預算金額（NTD）*</label><input type="number" id="t-total" min="0" placeholder="例：600000"></div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-total')">取消</button>
      <button class="btn btn-primary" onclick="saveTotalBudget()">儲存</button>
    </div>
  </div>
</div>

<div class="modal-overlay" id="modal-add">
  <div class="modal">
    <h3>新增預算項目</h3>
    <div class="form-group"><label>類別名稱 *</label><input type="text" id="a-cat" placeholder="例：場地費"></div>
    <div class="form-group"><label>預算金額（NTD）*</label><input type="number" id="a-total" placeholder="例：100000" min="0"></div>
    <div class="form-group"><label>已付金額（NTD）</label><input type="number" id="a-paid" placeholder="例：50000" min="0" value="0"></div>
    <div class="form-group"><label>廠商名稱</label><input type="text" id="a-vendor" placeholder="選填"></div>
    <div class="form-group"><label>備註</label><textarea id="a-note" rows="3" placeholder="選填" style="width:100%;font-family:inherit;font-size:13px;padding:8px 10px;border:0.5px solid #E6DCC8;border-radius:6px;resize:vertical"></textarea></div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-add')">取消</button>
      <button class="btn btn-primary" onclick="saveBudget()">儲存</button>
    </div>
  </div>
</div>

<div class="modal-overlay" id="modal-edit">
  <div class="modal">
    <h3>編輯預算項目</h3>
    <input type="hidden" id="e-id">
    <div class="form-group"><label>類別名稱 *</label><input type="text" id="e-cat"></div>
    <div class="form-group"><label>預算金額（NTD）</label><input type="number" id="e-total" min="0"></div>
    <div class="form-group"><label>已付金額（NTD）</label><input type="number" id="e-paid" min="0"></div>
    <div class="form-group"><label>廠商名稱</label><input type="text" id="e-vendor"></div>
    <div class="form-group"><label>備註</label><textarea id="e-note" rows="3" style="width:100%;font-family:inherit;font-size:13px;padding:8px 10px;border:0.5px solid #E6DCC8;border-radius:6px;resize:vertical"></textarea></div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-edit')">取消</button>
      <button class="btn btn-primary" onclick="updateBudget()">儲存</button>
    </div>
  </div>
</div>

<script>
const CSRF = <?= json_encode(csrfToken()) ?>;
const CAN_EDIT = <?= json_encode(hasEditPermission()) ?>;
let TOTAL_BUDGET = <?= $totalBudget ?>;
function esc(s){ return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

async function api(body) {
  const res = await fetch('/wedding/api/budget.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},body:JSON.stringify({csrf:CSRF,...body})});
  return res.json();
}

let selectMode = false;
let selectedIds = new Set();
let lastBudgetIds = [];

function toggleSelectMode() {
  selectMode = !selectMode;
  selectedIds.clear();
  document.getElementById('select-toggle-btn').classList.toggle('active', selectMode);
  loadBudget();
}

function exitSelectMode() {
  selectMode = false;
  selectedIds.clear();
  document.getElementById('select-toggle-btn').classList.remove('active');
  loadBudget();
}

function toggleRowSelect(id, cb) {
  if (cb.checked) selectedIds.add(id); else selectedIds.delete(id);
  cb.closest('.budget-row').classList.toggle('row-selected', cb.checked);
  updateBulkBar();
}

function toggleSelectAll() {
  const allSelected = lastBudgetIds.length > 0 && lastBudgetIds.every(id => selectedIds.has(id));
  if (allSelected) selectedIds.clear();
  else lastBudgetIds.forEach(id => selectedIds.add(id));
  loadBudget();
}

function updateBulkBar() {
  const bar = document.getElementById('bulk-bar');
  document.getElementById('bulk-count').textContent = selectedIds.size;
  bar.style.display = selectedIds.size > 0 ? 'flex' : 'none';
}

async function bulkDeleteBudget() {
  if (!selectedIds.size) return;
  if (!confirm(`確定要刪除這 ${selectedIds.size} 筆預算項目嗎？此操作無法復原。`)) return;
  const r = await api({ action: 'bulk_delete', ids: Array.from(selectedIds) });
  if (r.ok) { exitSelectMode(); } else alert(r.error);
}

async function loadBudget() {
  const res = await fetch('/wedding/api/budget.php');
  const data = await res.json();
  if (!data.ok) return;
  const items = data.data;
  const totalPaid      = items.reduce((s,b)=>s+Number(b.paid_amount),0);
  const totalAllocated = items.reduce((s,b)=>s+Number(b.total_amount),0);
  const totalRemaining = items.reduce((s,b)=>s+(Number(b.total_amount)-Number(b.paid_amount)),0);
  document.getElementById('b-paid').textContent      = '$'+totalPaid.toLocaleString();
  document.getElementById('b-remaining').textContent = '$'+totalRemaining.toLocaleString();
  document.getElementById('b-left').textContent      = '$'+(TOTAL_BUDGET-totalAllocated).toLocaleString();

  lastBudgetIds = items.map(b => b.id);

  document.getElementById('budget-list').innerHTML = items.length
    ? items.map(b=>{
        const pct = b.total_amount>0 ? Math.round(b.paid_amount/b.total_amount*100) : 0;
        const selected = selectedIds.has(b.id);
        return `<div class="budget-row${selected ? ' row-selected' : ''}" style="display:flex;align-items:center;justify-content:space-between;padding:14px 16px;border-bottom:0.5px solid #E6DCC8">
          ${selectMode ? `<input type="checkbox" class="bulk-chk" style="margin-right:12px" ${selected ? 'checked' : ''} onchange="toggleRowSelect(${b.id}, this)">` : ''}
          <div style="flex:1">
            <div style="font-size:13px;font-weight:500">${esc(b.category)}${b.vendor?` <span style="font-size:11px;color:#8A7D6A;font-weight:400">· ${esc(b.vendor)}</span>`:''}</div>
            <div class="progress"><div class="progress-bar" style="width:${pct}%;background:${esc(b.color)}"></div></div>
            <div style="font-size:11px;color:#8A7D6A;margin-top:4px">${pct}% 已付</div>
          </div>
          <div style="text-align:right;margin-left:20px">
            <div style="font-size:14px;font-weight:500">$${Number(b.paid_amount).toLocaleString()}</div>
            <div style="font-size:11px;color:#8A7D6A">/ $${Number(b.total_amount).toLocaleString()}</div>
          </div>
          <div style="margin-left:12px;display:flex;gap:6px">
            ${b.note ? `<button class="btn btn-sm" data-category="${escAttr(b.category)}" data-note="${escAttr(b.note)}" onclick="viewNote(this.dataset.category, this.dataset.note)">備註</button>` : ''}
            ${CAN_EDIT ? `<button class="btn btn-sm" data-item="${escAttr(JSON.stringify(b))}" onclick="openEdit(JSON.parse(this.dataset.item))">編輯</button>
            <button class="btn btn-sm btn-danger" onclick="delBudget(${b.id})">刪除</button>` : ''}
          </div>
        </div>`;
      }).join('')
    : '<div style="padding:24px;text-align:center;color:#8A7D6A">尚無預算項目</div>';
  updateBulkBar();
}

function viewNote(category, note) {
  document.getElementById('vn-title').textContent = category + ' 備註';
  document.getElementById('vn-body').textContent = note;
  openModal('modal-view-note');
}

function openEdit(b) {
  document.getElementById('e-id').value     = b.id;
  document.getElementById('e-cat').value    = b.category;
  document.getElementById('e-total').value  = b.total_amount;
  document.getElementById('e-paid').value   = b.paid_amount;
  document.getElementById('e-vendor').value = b.vendor||'';
  document.getElementById('e-note').value   = b.note||'';
  openModal('modal-edit');
}

function openTotalBudgetEdit() {
  document.getElementById('t-total').value = TOTAL_BUDGET;
  openModal('modal-total');
}

async function saveTotalBudget() {
  const total = parseInt(document.getElementById('t-total').value);
  if (isNaN(total) || total < 0) { alert('請輸入有效的總預算金額'); return; }
  const r = await api({action:'update_total', total_budget: total});
  if (r.ok) {
    TOTAL_BUDGET = total;
    document.getElementById('b-budget').textContent = '$'+total.toLocaleString();
    closeModal('modal-total');
    loadBudget();
  } else alert(r.error);
}

async function saveBudget() {
  const cat   = document.getElementById('a-cat').value.trim();
  const total = parseInt(document.getElementById('a-total').value)||0;
  if (!cat||!total) { alert('請填寫類別與預算金額'); return; }
  const r = await api({action:'create',category:cat,total_amount:total,paid_amount:parseInt(document.getElementById('a-paid').value)||0,vendor:document.getElementById('a-vendor').value,note:document.getElementById('a-note').value});
  if (r.ok) { closeModal('modal-add'); loadBudget(); ['a-cat','a-total','a-paid','a-vendor','a-note'].forEach(id=>document.getElementById(id).value=''); }
  else alert(r.error);
}

async function updateBudget() {
  const cat = document.getElementById('e-cat').value.trim();
  if (!cat) { alert('請填寫類別'); return; }
  const r = await api({action:'update',id:document.getElementById('e-id').value,category:cat,total_amount:parseInt(document.getElementById('e-total').value)||0,paid_amount:parseInt(document.getElementById('e-paid').value)||0,vendor:document.getElementById('e-vendor').value,note:document.getElementById('e-note').value});
  if (r.ok) { closeModal('modal-edit'); loadBudget(); }
  else alert(r.error);
}

async function delBudget(id) {
  if (!confirm('確定刪除？')) return;
  const r = await api({action:'delete',id});
  if (r.ok) loadBudget(); else alert(r.error);
}

function openModal(id){ document.getElementById(id).classList.add('open'); }
function closeModal(id){ document.getElementById(id).classList.remove('open'); }
loadBudget();
</script>
</div></div>
</body></html>
