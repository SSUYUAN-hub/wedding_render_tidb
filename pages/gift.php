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
  <button class="btn btn-primary" onclick="openAddGift()"><i class="ti ti-plus"></i> 登記禮金</button>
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
    <!-- G2（2026-10-21）：先選男方／女方，再以姓名搜尋該方賓客；選定後關係下方以小紅字帶出詳細關係 -->
    <div class="form-group"><label for="a-side">關係 *</label>
      <select id="a-side" onchange="onSideChange()">
        <option value="">請選擇</option>
        <option value="男方">男方</option>
        <option value="女方">女方</option>
      </select>
      <div id="a-rel-detail" class="g2-red" style="display:none"></div>
    </div>
    <div class="form-group" style="position:relative"><label for="a-name">賓客姓名 *</label>
      <input type="text" id="a-name" placeholder="請先選擇男方或女方，再輸入姓名" autocomplete="off" oninput="onNameInput()">
      <div id="a-sugg" class="g2-sugg" style="display:none"></div>
      <div id="a-hint" class="g2-hint" style="display:none"></div>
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
      <button class="btn btn-primary" id="a-save" onclick="saveGift()">儲存</button>
    </div>
  </div>
</div>

<!-- G2：確認視窗（同名、重複登記） -->
<div class="modal-overlay" id="modal-ask" style="z-index:120">
  <div class="modal" style="width:360px">
    <h3 id="ask-title" style="margin-bottom:6px"></h3>
    <div id="ask-sub" style="font-size:12px;color:#5E544A;margin-bottom:8px"></div>
    <div id="ask-sub2" style="margin-bottom:8px;display:none"></div>
    <div id="ask-body" style="line-height:1.6"></div>
    <div id="ask-note" style="font-size:12px;color:#74695C;line-height:1.6;margin-top:6px"></div>
    <div class="modal-footer">
      <button class="btn" id="ask-no">取消</button>
      <button class="btn btn-primary" id="ask-yes">確定</button>
    </div>
  </div>
</div>

<style>
.g2-red { color:#B23A22; font-size:11px; margin-top:5px; }
.g2-hint { color:#854F0B; background:#FAEEDA; border-radius:8px; padding:7px 10px; font-size:12px; line-height:1.6; margin-top:6px; }
.g2-sugg { border:1px solid #D9C6A5; border-radius:8px; box-shadow:0 8px 20px rgba(61,54,46,.14); margin-top:4px; max-height:240px; overflow-y:auto; background:#fff; }
.g2-it { display:block; width:100%; text-align:left; background:#fff; border:0; border-bottom:0.5px solid #E6DCC8; padding:9px 12px; font:inherit; color:#3D362E; cursor:pointer; }
.g2-it:last-child { border-bottom:0; }
.g2-it:hover, .g2-it:focus { background:#FFFBF3; }
.g2-it .s { display:block; font-size:11px; color:#74695C; margin-top:2px; }
.g2-tag { display:inline-block; font-size:10px; font-weight:500; padding:1px 7px; border-radius:99px; background:#FBEAE3; color:#B23A22; margin-left:6px; }
</style>

<script>
const CSRF = <?= json_encode(csrfToken()) ?>;
const CAN_EDIT = <?= json_encode(hasEditPermission()) ?>;
const methodLabel = {cash:'現金', envelope:'紅包', transfer:'轉帳', other:'其他'};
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
    const selected = selectedIds.has(g.id);
    const pairs = {
      '關係': esc(g.relation||'—'),
      '方式': '<span class="badge badge-gray">' + (methodLabel[g.method]||g.method) + '</span>',
      '備註': esc(g.note||'—')
    };
    return `<tr${selected ? ' class="row-selected"' : ''}>
      ${selectMode ? `<td style="text-align:center"><input type="checkbox" class="bulk-chk" ${selected ? 'checked' : ''} onchange="toggleRowSelect(${g.id}, this)"></td>` : ''}
      <td style="text-align:center">${esc(g.guest_name)}</td>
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

// ===== G2 登記禮金：男方／女方＋姓名搜尋 =====
const statusText = {confirmed:'已確認', pending:'待確認', declined:'婉拒'};
let g2Picked = null;          // 已點選的賓客 {id, name, relation}
let g2Confirm = {key: '', dup: false, newGuest: false};   // 確認只對當下的賓客／姓名有效
let g2Timer = null, g2Seq = 0;

function g2Key() {
  return document.getElementById('a-side').value + '|' + (g2Picked ? 'id:' + g2Picked.id : 'name:' + document.getElementById('a-name').value.trim());
}
function g2ResetConfirm() { g2Confirm = {key: g2Key(), dup: false, newGuest: false}; }
function g2ShowDetail(text) {
  const d = document.getElementById('a-rel-detail');
  d.style.display = text ? 'block' : 'none';
  d.textContent = text || '';
}
function g2Hint(text) {
  const h = document.getElementById('a-hint');
  h.style.display = text ? 'block' : 'none';
  h.textContent = text || '';
}
function g2HideSugg() { document.getElementById('a-sugg').style.display = 'none'; }

function openAddGift() {
  ['a-side','a-name','a-amt','a-note'].forEach(id => document.getElementById(id).value = '');
  document.getElementById('a-method').value = 'cash';
  g2Picked = null; g2ShowDetail(''); g2Hint(''); g2HideSugg(); g2ResetConfirm();
  document.getElementById('a-save').disabled = false;
  openModal('modal-add');
}
function onSideChange() {
  g2Picked = null; g2ShowDetail(''); g2ResetConfirm();   // 換方：清除已選的賓客與詳細關係
  g2Search();
}
function onNameInput() {
  const v = document.getElementById('a-name').value.trim();
  if (g2Picked && v !== g2Picked.name) { g2Picked = null; g2ShowDetail(''); }   // 改了姓名：不沿用上一位
  g2ResetConfirm();
  clearTimeout(g2Timer); g2Timer = setTimeout(g2Search, 250);
}
async function g2Search() {
  const side = document.getElementById('a-side').value;
  const q = document.getElementById('a-name').value.trim();
  const box = document.getElementById('a-sugg');
  if (!side) { g2HideSugg(); g2Hint(q ? '請先選擇男方或女方' : ''); return; }
  if (!q || g2Picked) { g2HideSugg(); g2Hint(''); if (!g2Picked) g2ShowDetail(''); return; }
  const seq = ++g2Seq;
  const res = await fetch('/wedding/api/gift.php?guest_search=1&side=' + encodeURIComponent(side) + '&q=' + encodeURIComponent(q));
  const d = await res.json();
  if (seq !== g2Seq) return;   // 只採用最後一次搜尋的結果
  if (!d.ok) { g2HideSugg(); g2Hint(d.error || '搜尋失敗'); return; }
  g2RenderSugg(d.data, side, q);
}
function g2RenderSugg(list, side, q) {
  const box = document.getElementById('a-sugg');
  if (!list.length) {
    g2HideSugg();
    g2ShowDetail(side + '親友');
    g2Hint(side + '名單中找不到「' + q + '」。儲存後會新增到賓客名單，並標記「不在名單中」，之後可在賓客管理確認。');
    return;
  }
  g2Hint(''); g2ShowDetail('');
  box.innerHTML = list.map(c => `<button type="button" class="g2-it" data-g="${escAttr(JSON.stringify(c))}" onclick="g2Pick(JSON.parse(this.dataset.g))">`
    + `<span style="font-weight:500">${esc(c.name)}</span>${c.not_in_list == 1 ? '<span class="g2-tag">不在名單中</span>' : ''}`
    + `<span class="s">${c.rsvp_name ? '表單填：' + esc(c.rsvp_name) + '・' : ''}${esc(c.relation || '—')}・${statusText[c.rsvp_status] || ''}</span></button>`).join('');
  box.style.display = 'block';
}
function g2Pick(c) {
  g2Picked = {id: c.id, name: c.name, relation: c.relation};
  document.getElementById('a-name').value = c.name;
  g2ShowDetail(c.relation); g2Hint(''); g2HideSugg(); g2ResetConfirm();
}

// 確認視窗：回傳 true（確定）／false（取消）
function g2Ask(opt) {
  return new Promise(resolve => {
    document.getElementById('ask-title').textContent = opt.title || '';
    document.getElementById('ask-sub').textContent = opt.sub || '';
    document.getElementById('ask-body').textContent = opt.body || '';
    document.getElementById('ask-note').innerHTML = opt.noteHtml || '';
    const s2 = document.getElementById('ask-sub2');
    s2.innerHTML = opt.sub2Html || ''; s2.style.display = opt.sub2Html ? 'block' : 'none';
    const yes = document.getElementById('ask-yes'), no = document.getElementById('ask-no');
    yes.textContent = opt.yes || '確定'; no.textContent = opt.no || '取消';
    const done = v => { yes.onclick = no.onclick = null; closeModal('modal-ask'); resolve(v); };
    yes.onclick = () => done(true); no.onclick = () => done(false);
    openModal('modal-ask');
  });
}

async function saveGift() {
  const side = document.getElementById('a-side').value;
  const name = document.getElementById('a-name').value.trim();
  const amt  = parseInt(document.getElementById('a-amt').value);
  if (!side) { alert('請選擇男方或女方'); return; }
  if (!name || !amt || amt <= 0) { alert('請填寫姓名與金額'); return; }
  if (g2Confirm.key !== g2Key()) g2ResetConfirm();
  const btn = document.getElementById('a-save');
  btn.disabled = true;
  try {
    for (let round = 0; round < 4; round++) {
      const body = {csrf: CSRF, action: 'create', side, guest_name: name, guest_id: g2Picked ? g2Picked.id : 0,
        amount: amt, method: document.getElementById('a-method').value, note: document.getElementById('a-note').value,
        confirm_new: g2Confirm.newGuest ? 1 : 0, confirm_dup: g2Confirm.dup ? 1 : 0};
      const res = await fetch('/wedding/api/gift.php', {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': CSRF}, body: JSON.stringify(body)});
      const r = await res.json();
      if (r.ok) { closeModal('modal-add'); loadGifts(); return; }
      const need = r.data && r.data.need;
      if (need === 'same_name') {
        const cs = r.data.candidates || [];
        if (cs.length === 1) {
          const c = cs[0];
          const ok = await g2Ask({title: '名單中已有同名的「' + c.name + '」', sub: (c.relation || '—') + '・' + (statusText[c.rsvp_status] || ''),
            body: '要連結到這位賓客嗎？', noteHtml: '確定：連結這位賓客，關係帶出「' + esc(c.relation || '') + '」<br>取消：另外新增一位「不在名單中」的賓客'});
          if (ok) { g2Pick(c); } else { g2Confirm.newGuest = true; }
          continue;
        }
        const ok = await g2Ask({title: side + '名單中有 ' + cs.length + ' 位同名的「' + name + '」', body: '請從清單中選擇要連結的賓客。',
          noteHtml: '都不是的話，按「新增為不在名單中」', yes: '新增為不在名單中', no: '從清單選擇'});
        if (ok) { g2Confirm.newGuest = true; continue; }
        g2RenderSugg(cs, side, name);
        return;
      }
      if (need === 'dup') {
        const last = r.data.last;
        const mNow = document.getElementById('a-method').value;
        const ok = await g2Ask({title: '「' + r.data.name + '」已登記過 ' + r.data.count + ' 筆禮金',
          sub: last ? '上一筆：$' + Number(last.amount).toLocaleString() + '・' + (methodLabel[last.method] || last.method) : '',
          sub2Html: '<span style="display:inline-block;margin-top:2px;padding:4px 10px;border-radius:8px;background:#FAEEDA;color:#854F0B;font-size:13px;font-weight:500">本次：$' + amt.toLocaleString() + '・' + esc(methodLabel[mNow] || mNow) + '</span>',
          body: '仍要加入這一筆嗎？', yes: '仍要加入'});
        if (!ok) return;
        g2Confirm.dup = true;
        continue;
      }
      alert(r.error || '儲存失敗');
      if (res.status === 409) { g2Picked = null; g2ShowDetail(''); g2ResetConfirm(); g2Search(); }
      return;
    }
  } finally {
    btn.disabled = false;
  }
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
