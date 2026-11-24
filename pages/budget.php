<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermission('budget');
$pageTitle = '預算追蹤';
$pageStyles = ['budget.css'];   // G30 細項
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
  <button class="btn btn-primary" onclick="openAdd()"><i class="ti ti-plus"></i> 新增項目</button>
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

<div class="modal-overlay" id="modal-view-details">
  <div class="modal budget-modal">
    <h3 id="vd-title">細項</h3>
    <div class="bd-list" id="vd-body"></div>
    <div class="bd-sum" id="vd-sum"></div>
    <div class="bd-note" id="vd-note" hidden><span>備註</span><div></div></div>
    <div class="modal-footer"><button class="btn" onclick="closeModal('modal-view-details')">關閉</button></div>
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
  <div class="modal budget-modal">
    <h3>新增預算項目</h3>
    <div class="form-group"><label>類別名稱 *</label><input type="text" id="a-cat" placeholder="例：場地費"></div>
    <div class="bd-editor" id="a-details"></div>
    <div class="bd-two">
      <div class="form-group"><label id="a-total-label">預算金額（NTD）*</label><input type="number" id="a-total" placeholder="例：100000" min="0" oninput="bdRefresh('a')"></div>
      <div class="form-group"><label>主項目已付（NTD，選填）</label><input type="number" id="a-paid" placeholder="例：50000" min="0" value="0" oninput="bdRefresh('a')"></div>
    </div>
    <div class="bd-check" id="a-check"></div>
    <div class="form-group"><label>廠商名稱</label><input type="text" id="a-vendor" placeholder="選填"></div>
    <div class="form-group"><label>備註</label><textarea id="a-note" rows="3" placeholder="選填" style="width:100%;font-family:inherit;font-size:13px;padding:8px 10px;border:0.5px solid #E6DCC8;border-radius:6px;resize:vertical"></textarea></div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-add')">取消</button>
      <button class="btn btn-primary" onclick="saveBudget()">儲存</button>
    </div>
  </div>
</div>

<div class="modal-overlay" id="modal-edit">
  <div class="modal budget-modal">
    <h3>編輯預算項目</h3>
    <input type="hidden" id="e-id">
    <div class="form-group"><label>類別名稱 *</label><input type="text" id="e-cat"></div>
    <div class="bd-editor" id="e-details"></div>
    <div class="bd-two">
      <div class="form-group"><label id="e-total-label">預算金額（NTD）</label><input type="number" id="e-total" min="0" oninput="bdRefresh('e')"></div>
      <div class="form-group"><label>主項目已付（NTD，選填）</label><input type="number" id="e-paid" min="0" oninput="bdRefresh('e')"></div>
    </div>
    <div class="bd-check" id="e-check"></div>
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
  const paidOf = b => Number(b.paid_total ?? b.paid_amount);
  const totalPaid      = items.reduce((s,b)=>s+paidOf(b),0);
  const totalAllocated = items.reduce((s,b)=>s+Number(b.total_amount),0);
  const totalRemaining = items.reduce((s,b)=>s+(Number(b.total_amount)-paidOf(b)),0);
  document.getElementById('b-paid').textContent      = '$'+totalPaid.toLocaleString();
  document.getElementById('b-remaining').textContent = '$'+totalRemaining.toLocaleString();
  document.getElementById('b-left').textContent      = '$'+(TOTAL_BUDGET-totalAllocated).toLocaleString();

  lastBudgetIds = items.map(b => b.id);
  budgetById = {};
  items.forEach(b => { budgetById[b.id] = b; });

  document.getElementById('budget-list').innerHTML = items.length
    ? items.map(b=>{
        const paid = paidOf(b), total = Number(b.total_amount);
        const pct = total>0 ? Math.min(100, Math.round(paid/total*100)) : 0;
        const selected = selectedIds.has(b.id);
        const details = b.details || [];
        return `<div class="budget-row${selected ? ' row-selected' : ''}" style="display:flex;align-items:center;justify-content:space-between;padding:14px 16px;border-bottom:0.5px solid #E6DCC8">
          ${selectMode ? `<input type="checkbox" class="bulk-chk" style="margin-right:12px" ${selected ? 'checked' : ''} onchange="toggleRowSelect(${b.id}, this)">` : ''}
          <div style="flex:1;min-width:0">
            <div style="font-size:13px;font-weight:500">${esc(b.category)}${b.vendor?` <span style="font-size:11px;color:#8A7D6A;font-weight:400">· ${esc(b.vendor)}</span>`:''}${details.length?`<span class="bd-tag">${details.length} 個細項</span>`:''}${b.paid_mismatch?'<span class="bd-tag bd-warn">已付待核對</span>':''}</div>
            <div class="progress"><div class="progress-bar" style="width:${pct}%;background:${esc(b.color)}"></div></div>
            <div style="font-size:11px;color:#8A7D6A;margin-top:4px">${pct}% 已付</div>
          </div>
          <div style="text-align:right;margin-left:20px">
            <div style="font-size:14px;font-weight:500">$${paid.toLocaleString()}</div>
            <div style="font-size:11px;color:#8A7D6A">/ $${total.toLocaleString()}</div>
          </div>
          <div style="margin-left:12px;display:flex;gap:6px">
            <button class="btn btn-sm" onclick="viewDetails(${b.id})">詳細</button>
            ${CAN_EDIT ? `<button class="btn btn-sm" onclick="openEdit(budgetById[${b.id}])">編輯</button>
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
  document.getElementById('e-paid').value   = Number(b.paid_amount) || '';
  bdState.e = (b.details || []).map(d => ({name:d.name, unit_price:Number(d.unit_price), quantity:Number(d.quantity), paid_amount:Number(d.paid_amount)}));
  bdRender('e');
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
  const err   = bdValidate('a');
  if (err) { alert(err); return; }
  const details = bdPayload('a');
  const total = details.length ? bdSum('a').total : (parseInt(document.getElementById('a-total').value)||0);
  if (!cat||!total) { alert('請填寫類別與預算金額（或新增細項）'); return; }
  const r = await api({action:'create',category:cat,total_amount:total,paid_amount:parseInt(document.getElementById('a-paid').value)||0,vendor:document.getElementById('a-vendor').value,note:document.getElementById('a-note').value,details});
  if (r.ok) { closeModal('modal-add'); loadBudget(); }
  else alert(r.error);
}

async function updateBudget() {
  const cat = document.getElementById('e-cat').value.trim();
  if (!cat) { alert('請填寫類別'); return; }
  const err = bdValidate('e');
  if (err) { alert(err); return; }
  const details = bdPayload('e');
  const total = details.length ? bdSum('e').total : (parseInt(document.getElementById('e-total').value)||0);
  const r = await api({action:'update',id:document.getElementById('e-id').value,category:cat,total_amount:total,paid_amount:parseInt(document.getElementById('e-paid').value)||0,vendor:document.getElementById('e-vendor').value,note:document.getElementById('e-note').value,details});
  if (r.ok) { closeModal('modal-edit'); loadBudget(); }
  else alert(r.error);
}

async function delBudget(id) {
  if (!confirm('確定刪除？')) return;
  const r = await api({action:'delete',id});
  if (r.ok) loadBudget(); else alert(r.error);
}

// ---- G30：預算細項 ----
let budgetById = {};
const bdState = {a: [], e: []};
const money = n => '$' + Number(n || 0).toLocaleString();
// G30R1：細項改在獨立視窗顯示，合計只列「本項合計、已付」（已付＝總已付，不再分開列出以免誤會重複）
function viewDetails(id){
  const b = budgetById[id]; if (!b) return;
  const own = Number(b.paid_amount), dPaid = Number(b.details_paid);
  document.getElementById('vd-title').textContent = b.category + (b.vendor ? ' · ' + b.vendor : '');
  document.getElementById('vd-body').innerHTML = !b.details.length ? '<div class="bd-empty">尚無細項</div>' : `<div class="bd-line bd-head"><span>細項</span><span class="bd-num">金額</span><span class="bd-num">已付</span></div>`
    + b.details.map(d => {
        const q = Number(d.quantity), p = Number(d.unit_price);
        return `<div class="bd-line"><span class="bd-name">${esc(d.name)}${q > 1 ? `<small>${p.toLocaleString()} × ${q.toLocaleString()}</small>` : ''}</span><span class="bd-num">${money(p*q)}</span><span class="bd-num">${Number(d.paid_amount) ? money(d.paid_amount) : '—'}</span></div>`;
      }).join('');
  document.getElementById('vd-sum').innerHTML = `本項合計 <b>${money(b.total_amount)}</b>，已付 <b>${money(b.paid_total)}</b>`
    + (b.paid_mismatch ? `<div class="bd-mismatch">細項已付加總 ${money(dPaid)} 與主項目已付 ${money(own)} 不同（差 ${money(Math.abs(own - dPaid))}），請核對；已付以主項目為準。</div>` : '');
  // G30R2：備註併入「詳細」視窗，清單只留 詳細／編輯／刪除
  const note = document.getElementById('vd-note');
  note.hidden = !b.note;
  note.querySelector('div').textContent = b.note || '';
  openModal('modal-view-details');
}
function openAdd(){
  ['a-cat','a-total','a-vendor','a-note'].forEach(id => document.getElementById(id).value = '');
  document.getElementById('a-paid').value = '';
  bdState.a = []; bdRender('a'); openModal('modal-add');
}
function bdSum(k){
  let total = 0, paid = 0;
  bdState[k].forEach(d => { total += (Number(d.unit_price)||0) * (Number(d.quantity)||0); paid += Number(d.paid_amount)||0; });
  return {total, paid};
}
function bdRender(k){
  const rows = bdState[k];
  const box = document.getElementById(k + '-details');
  box.innerHTML = `<div class="bd-ed-head"><span>細項</span><button type="button" class="btn btn-sm" onclick="bdAdd('${k}')"><i class="ti ti-plus"></i> 新增細項</button></div>`
    + (rows.length ? `<div class="bd-ed-row bd-ed-label"><span>名稱</span><span>單價</span><span>數量</span><span class="bd-num">金額</span><span>已付</span><span></span></div>` : '<div class="bd-ed-empty">尚無細項；新增細項後，預算金額會自動等於細項合計。</div>')
    + rows.map((d,i) => `<div class="bd-ed-row">
        <input type="text" maxlength="100" aria-label="細項名稱" placeholder="例：宴席" value="${escAttr(d.name)}" oninput="bdSet('${k}',${i},'name',this.value)">
        <input type="number" min="0" inputmode="numeric" aria-label="單價" placeholder="單價" value="${d.unit_price === '' ? '' : d.unit_price}" oninput="bdSet('${k}',${i},'unit_price',this.value)">
        <input type="number" min="1" inputmode="numeric" aria-label="數量" placeholder="數量" value="${d.quantity}" oninput="bdSet('${k}',${i},'quantity',this.value)">
        <span class="bd-num" id="${k}-amt-${i}">${money((Number(d.unit_price)||0)*(Number(d.quantity)||0))}</span>
        <input type="number" min="0" inputmode="numeric" aria-label="已付" value="${d.paid_amount ? d.paid_amount : ''}" placeholder="已付" oninput="bdSet('${k}',${i},'paid_amount',this.value)">
        <button type="button" class="bd-del" aria-label="刪除此細項" onclick="bdRemove('${k}',${i})"><i class="ti ti-x"></i></button>
      </div>`).join('');
  bdRefresh(k);
}
function bdAdd(k){ bdState[k].push({name:'', unit_price:'', quantity:1, paid_amount:0}); bdRender(k); const ins = document.querySelectorAll('#' + k + '-details .bd-ed-row:not(.bd-ed-label) input[type=text]'); ins[ins.length-1]?.focus(); }
function bdRemove(k,i){ bdState[k].splice(i,1); bdRender(k); }
function bdSet(k,i,f,v){
  bdState[k][i][f] = f === 'name' ? v : (v === '' ? '' : Number(v));
  if (f === 'unit_price' || f === 'quantity') { const d = bdState[k][i]; document.getElementById(`${k}-amt-${i}`).textContent = money((Number(d.unit_price)||0)*(Number(d.quantity)||0)); }
  bdRefresh(k);
}
// 有細項時預算金額改為自動合計（唯讀）；即時顯示已付核對結果
function bdRefresh(k){
  const has = bdState[k].length > 0, s = bdSum(k);
  const totalEl = document.getElementById(k + '-total');
  totalEl.readOnly = has;
  totalEl.classList.toggle('bd-auto', has);
  if (has) totalEl.value = s.total;
  document.getElementById(k + '-total-label').textContent = has ? '預算金額（細項合計，自動計算）' : (k === 'a' ? '預算金額（NTD）*' : '預算金額（NTD）');
  const own = parseInt(document.getElementById(k + '-paid').value) || 0;
  const box = document.getElementById(k + '-check');
  if (!has || (!own && !s.paid)) { box.className = 'bd-check'; box.textContent = ''; return; }
  if (own && s.paid && own !== s.paid) { box.className = 'bd-check warn'; box.textContent = `細項已付合計 ${money(s.paid)} 與主項目已付 ${money(own)} 不同（差 ${money(Math.abs(own - s.paid))}），請核對；仍可儲存，統計以主項目已付為準。`; return; }
  box.className = 'bd-check ok';
  box.textContent = own && s.paid ? `細項已付合計與主項目已付相符：${money(own)}` : (own ? `總已付以主項目已付計：${money(own)}` : `主項目已付未填，總已付以細項已付合計計：${money(s.paid)}`);
}
function bdValidate(k){
  for (const [i,d] of bdState[k].entries()) {
    const no = i + 1;
    if (!String(d.name).trim()) return `第 ${no} 筆細項請填寫名稱`;
    if (!(Number(d.quantity) >= 1) || !Number.isInteger(Number(d.quantity))) return `第 ${no} 筆細項數量至少為 1 的整數`;
    for (const [f,label] of [['unit_price','單價'],['paid_amount','已付']]) { const v = d[f] === '' ? 0 : Number(d[f]); if (!(v >= 0) || !Number.isInteger(v)) return `第 ${no} 筆細項${label}需為 0 以上的整數`; }
  }
  return '';
}
function bdPayload(k){ return bdState[k].map(d => ({name:String(d.name).trim(), unit_price:Number(d.unit_price)||0, quantity:Number(d.quantity)||1, paid_amount:Number(d.paid_amount)||0})); }

function openModal(id){ document.getElementById(id).classList.add('open'); }
function closeModal(id){ document.getElementById(id).classList.remove('open'); }
loadBudget();
</script>
</div></div>
</body></html>
