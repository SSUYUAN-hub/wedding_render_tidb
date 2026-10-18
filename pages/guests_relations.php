<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requireAdmin(); // 關係分類是結構設定，跟桌次一樣只有最高權限能進來管理
$pageTitle = '關係分類管理';
require_once __DIR__ . '/../includes/layout.php';
?>

<div class="topbar">
  <h2>關係分類管理</h2>
  <div class="topbar-actions">
    <a class="btn" href="/wedding/pages/guests.php"><i class="ti ti-arrow-left"></i> 返回賓客管理</a>
    <button class="btn btn-primary" onclick="openAddTopModal()"><i class="ti ti-plus"></i> 新增跟誰有關分類</button>
  </div>
</div>

<div class="content">
  <div class="card" style="padding:14px 16px;margin-bottom:16px">
    <div class="who-hint" style="margin:0"><i class="ti ti-info-circle"></i> 這裡管理的是「跟誰有關」與「關係類別」的分類結構，一般有編輯權限的人只能在既有分類裡幫賓客選用，不能新增、改名或刪除分類本身。</div>
  </div>

  <div id="who-list"></div>
</div>

<!-- 新增跟誰有關分類 -->
<div class="modal-overlay" id="modal-add-top">
  <div class="modal">
    <h3>新增跟誰有關分類</h3>
    <div class="form-group"><label>分類名稱 *</label><input type="text" id="top-name" placeholder="例：女方-伴娘"></div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-add-top')">取消</button>
      <button class="btn btn-primary" onclick="saveAddTop()">儲存</button>
    </div>
  </div>
</div>

<!-- 改名（頂層或關係類別通用） -->
<div class="modal-overlay" id="modal-rename">
  <div class="modal">
    <h3 id="rename-title">修改名稱</h3>
    <div class="form-group"><label>名稱 *</label><input type="text" id="rename-name"></div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-rename')">取消</button>
      <button class="btn btn-primary" onclick="saveRename()">儲存</button>
    </div>
  </div>
</div>

<!-- 刪除頂層分類前的連動提醒（沒有人使用，但底下有子項） -->
<div class="modal-overlay" id="modal-confirm-cascade">
  <div class="modal">
    <h3 id="cascade-title">確認刪除</h3>
    <div class="who-blocked-group" id="cascade-body"></div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-confirm-cascade')">取消</button>
      <button class="btn" style="background:#B23A22;color:#fff;border:none" onclick="confirmCascadeDelete()">確認刪除</button>
    </div>
  </div>
</div>

<!-- 刪除被擋：列出使用中的賓客，可點名字快速修改關係 -->
<div class="modal-overlay" id="modal-blocked">
  <div class="modal">
    <h3 id="blocked-title"><i class="ti ti-alert-triangle" style="color:#B23A22"></i> <span id="blocked-title-text"></span></h3>
    <div id="blocked-resolved-banner" class="who-resolved-banner" style="display:none"><i class="ti ti-circle-check"></i> <span id="blocked-resolved-text"></span></div>
    <div class="who-blocked-group" id="blocked-body"></div>
    <div class="modal-footer" id="blocked-footer-normal">
      <button class="btn btn-primary" onclick="closeModal('modal-blocked')">關閉</button>
    </div>
    <div class="modal-footer" id="blocked-footer-resolved" style="display:none">
      <button class="btn" onclick="closeModal('modal-blocked')">取消</button>
      <button class="btn" style="background:#B23A22;color:#fff;border:none" onclick="retryDeleteAfterResolved()">確認刪除</button>
    </div>
  </div>
</div>

<!-- 點賓客姓名快速修改關係 -->
<div class="modal-overlay" id="modal-quickfix">
  <div class="modal">
    <h3><i class="ti ti-user-edit"></i> 修改「<span id="qf-guest-name"></span>」的關係</h3>
    <div class="who-readonly-box" id="qf-readonly"></div>
    <div class="form-group"><label>跟誰有關</label><select id="qf-top" onchange="onQfTopChange()"></select></div>
    <div class="form-group"><label>關係類別</label><select id="qf-sub"></select></div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-quickfix')">取消</button>
      <button class="btn btn-primary" onclick="saveQuickfix()">儲存</button>
    </div>
  </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/Sortable/1.15.2/Sortable.min.js"></script>
<script>
const CSRF = <?= json_encode(csrfToken()) ?>;
let whoTree = [];
let expandedTops = new Set();

function esc(s){ return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
function openModal(id){ document.getElementById(id).classList.add('open'); }
function closeModal(id){ document.getElementById(id).classList.remove('open'); }

async function loadTree() {
  const res = await fetch('/wedding/api/whos.php');
  const data = await res.json();
  if (!data.ok) { alert(data.error || '讀取失敗'); return; }
  whoTree = data.data;
  renderTree();
}

function usageBadge(n) {
  return `<span class="badge ${n > 0 ? 'badge-purple' : 'badge-gray'}">${n} 位賓客使用中</span>`;
}

function renderTree() {
  const list = document.getElementById('who-list');
  if (!whoTree.length) {
    list.innerHTML = '<div class="card" style="padding:24px;color:#8A7D6A;font-size:13px;text-align:center">尚無分類，請先新增「跟誰有關」分類</div>';
    return;
  }
  list.innerHTML = whoTree.map(function(top){
    const isOpen = expandedTops.has(top.id);
    const childrenHtml = top.children.map(function(c){
      return `<div class="who-child-row" data-id="${c.id}">
        <i class="ti ti-grip-vertical drag-handle"></i>
        <span class="who-child-label">${esc(c.label)}
          <i class="ti ti-pencil tname-edit" onclick="openRename(${c.id}, '${esc(c.label)}')"></i>
          <i class="ti ti-trash tname-edit" onclick="deleteNode(${c.id}, '${esc(c.label)}', false)"></i>
        </span>
        ${usageBadge(c.usage)}
      </div>`;
    }).join('');
    return `<div class="table-row" data-id="${top.id}">
      <div class="table-row-head${isOpen ? ' open' : ''}" onclick="toggleTop(${top.id})">
        <i class="ti ti-grip-vertical drag-handle" onclick="event.stopPropagation()"></i>
        <i class="ti ti-chevron-right chev"></i>
        <div class="table-row-main">
          <div class="tname">${esc(top.label)}
            <i class="ti ti-pencil tname-edit" onclick="event.stopPropagation(); openRename(${top.id}, '${esc(top.label)}')"></i>
            <i class="ti ti-trash tname-edit" onclick="event.stopPropagation(); deleteNode(${top.id}, '${esc(top.label)}', true)"></i>
          </div>
          <div class="tmeta">${top.children.length} 個關係類別・${usageBadge(top.usage)}</div>
        </div>
      </div>
      <div class="table-row-body${isOpen ? ' open' : ''}">
        <div class="who-children-list" id="who-children-${top.id}">${childrenHtml}</div>
        <div class="who-add-row">
          <input type="text" placeholder="新增關係類別，例如「鄰居」" id="add-child-input-${top.id}" onkeydown="if(event.key==='Enter') addChild(${top.id})">
          <button onclick="addChild(${top.id})"><i class="ti ti-plus"></i> 新增</button>
        </div>
      </div>
    </div>`;
  }).join('');
  setupWhoSortable();
}

function toggleTop(id) {
  if (expandedTops.has(id)) expandedTops.delete(id); else expandedTops.add(id);
  renderTree();
}

// 拖曳排序：頂層（#who-list）跟每個展開中分類的子層（各自的 #who-children-<id>）分開各自一個 Sortable 實例，
// 子層之間刻意不共用同一個 group，所以沒辦法把子分類拖到別的頂層分類底下，只能在同一個頂層裡調整順序
// （跟桌次管理 pages/seats.php 的拖曳排序是同一套 SortableJS 用法）
let topSortable = null;
let childSortables = {};

function setupWhoSortable() {
  const list = document.getElementById('who-list');
  if (topSortable) { topSortable.destroy(); topSortable = null; }
  if (list && typeof Sortable !== 'undefined') {
    topSortable = Sortable.create(list, {
      handle: '.drag-handle',
      animation: 150,
      onEnd: async function(evt) {
        if (evt.oldIndex === evt.newIndex) return;
        // 不依賴拖完後重新讀 DOM 順序，直接用拖曳的「原位置／新位置」對我們手上的
        // whoTree 資料做插入搬移（splice），確保一定是插入式排序，不會變成頭尾對調
        const moved = whoTree.splice(evt.oldIndex, 1)[0];
        whoTree.splice(evt.newIndex, 0, moved);
        renderTree();
        const ids = whoTree.map(function(t){ return t.id; });
        const res = await postWhos('reorder_top', { ids });
        if (!res.ok) { alert(res.error); loadTree(); }
      }
    });
  }

  Object.keys(childSortables).forEach(function(id) { childSortables[id].destroy(); });
  childSortables = {};
  expandedTops.forEach(function(topId) {
    const el = document.getElementById('who-children-' + topId);
    if (!el || typeof Sortable === 'undefined') return;
    childSortables[topId] = Sortable.create(el, {
      handle: '.drag-handle',
      animation: 150,
      onEnd: async function(evt) {
        if (evt.oldIndex === evt.newIndex) return;
        const top = whoTree.find(function(t){ return t.id === topId; });
        if (!top) return;
        const moved = top.children.splice(evt.oldIndex, 1)[0];
        top.children.splice(evt.newIndex, 0, moved);
        renderTree();
        const ids = top.children.map(function(c){ return c.id; });
        const res = await postWhos('reorder_child', { parent_id: topId, ids });
        if (!res.ok) { alert(res.error); loadTree(); }
      }
    });
  });
}

function openAddTopModal() {
  document.getElementById('top-name').value = '';
  openModal('modal-add-top');
}

async function saveAddTop() {
  const name = document.getElementById('top-name').value.trim();
  if (!name) { alert('請輸入分類名稱'); return; }
  const res = await postWhos('create_top', { name });
  if (res.ok) { closeModal('modal-add-top'); loadTree(); }
  else alert(res.error);
}

async function addChild(parentId) {
  const input = document.getElementById('add-child-input-' + parentId);
  const name = input.value.trim();
  if (!name) { alert('請輸入關係類別名稱'); return; }
  const res = await postWhos('create_child', { parent_id: parentId, name });
  if (res.ok) { input.value = ''; expandedTops.add(parentId); loadTree(); }
  else alert(res.error);
}

let renamingId = null;
function openRename(id, name) {
  renamingId = id;
  document.getElementById('rename-title').textContent = '修改名稱：' + name;
  document.getElementById('rename-name').value = name;
  openModal('modal-rename');
}

async function saveRename() {
  const name = document.getElementById('rename-name').value.trim();
  if (!name) { alert('請輸入名稱'); return; }
  const res = await postWhos('rename', { id: renamingId, name });
  if (res.ok) { closeModal('modal-rename'); loadTree(); }
  else alert(res.error);
}

// 刪除：頂層分類如果底下還有子項（不管有沒有人用），先提示會連動刪除；
// 真正的「有人在用、不能刪」判斷一律交給後端回應處理
let deletingId = null;
let deletingIsTop = null;

function deleteNode(id, label, isTop) {
  deletingId = id;
  deletingIsTop = isTop;
  if (isTop) {
    const top = whoTree.find(t => t.id === id);
    if (top && top.children.length > 0) {
      document.getElementById('cascade-title').textContent = `確認刪除「${label}」`;
      document.getElementById('cascade-body').innerHTML =
        `這會連同底下 ${top.children.length} 個關係類別一起刪除：<br>` +
        top.children.map(c => `<span class="who-guest-chip" style="cursor:default">${esc(c.label)}</span>`).join('');
      openModal('modal-confirm-cascade');
      return;
    }
  }
  if (!confirm(`確定要刪除「${label}」嗎？`)) return;
  doDelete();
}

function confirmCascadeDelete() {
  closeModal('modal-confirm-cascade');
  doDelete();
}

async function doDelete() {
  const res = await postWhos('delete', { id: deletingId });
  if (res.ok) {
    loadTree();
  } else if (res.data && res.data.blocked) {
    showBlockedModal(res.data.blocked);
  } else {
    alert(res.error);
  }
}

function retryDeleteAfterResolved() {
  doDelete();
}

// ---- 被擋刪除清單：可點賓客姓名快速修改關係，即時更新清單，不用重整頁面 ----
let currentBlocked = [];

function showBlockedModal(blocked) {
  currentBlocked = blocked;
  document.getElementById('blocked-title-text').textContent = '還有賓客使用這個分類';
  document.getElementById('blocked-resolved-banner').style.display = 'none';
  renderBlockedBody();
  openModal('modal-blocked');
}

function renderBlockedBody() {
  const totalGuests = currentBlocked.reduce((n, g) => n + g.guests.length, 0);
  const body = document.getElementById('blocked-body');
  const normalFooter = document.getElementById('blocked-footer-normal');
  const resolvedFooter = document.getElementById('blocked-footer-resolved');

  if (totalGuests === 0) {
    body.innerHTML = '已經沒有賓客使用這個分類了。';
    normalFooter.style.display = 'none';
    resolvedFooter.style.display = 'flex';
    return;
  }

  normalFooter.style.display = 'flex';
  resolvedFooter.style.display = 'none';
  body.innerHTML = currentBlocked.map(function(group){
    if (!group.guests.length) return '';
    return `<div class="t">${esc(group.label)}</div>` +
      group.guests.map(g => `<button class="who-guest-chip" onclick="openQuickfix(${g.id}, '${esc(g.name)}')">${esc(g.name)} <i class="ti ti-pencil"></i></button>`).join('');
  }).join('');
}

async function openQuickfix(guestId, guestName) {
  const res = await fetch('/wedding/api/guests.php?id=' + guestId);
  const data = await res.json();
  if (!data.ok) { alert(data.error || '找不到這位賓客'); return; }
  const g = data.data;

  document.getElementById('qf-guest-name').textContent = guestName;
  document.getElementById('qf-readonly').innerHTML =
    (g.phone ? `<div class="who-detail-row"><span class="label">電話</span><span>${esc(g.phone)}</span></div>` : '') +
    `<div class="who-detail-row"><span class="label">桌次</span><span>${esc(g.table_name || '尚未安排')}</span></div>` +
    `<div class="who-detail-row"><span class="label">出席人數</span><span>${g.headcount} 人</span></div>` +
    `<div class="who-detail-row"><span class="label">目前關係</span><span style="color:#B23A22">${esc(g.relation || '未分類')}</span></div>`;

  const topSel = document.getElementById('qf-top');
  topSel.innerHTML = '<option value="">請選擇</option>' + whoTree.map(t => `<option value="${t.id}">${esc(t.label)}</option>`).join('');

  let presetTop = '';
  for (const t of whoTree) {
    if ((t.children || []).some(c => String(c.id) === String(g.relation_type_id))) { presetTop = t.id; break; }
  }
  topSel.value = presetTop;
  onQfTopChange(g.relation_type_id);

  document.getElementById('modal-quickfix').dataset.guestId = guestId;
  openModal('modal-quickfix');
}

function onQfTopChange(presetSubId) {
  const topId = document.getElementById('qf-top').value;
  const sel = document.getElementById('qf-sub');
  const top = whoTree.find(t => String(t.id) === String(topId));
  const children = top ? top.children : [];
  sel.innerHTML = '<option value="">請選擇</option>' + children.map(c => `<option value="${c.id}">${esc(c.label)}</option>`).join('');
  if (presetSubId) sel.value = presetSubId;
}

async function saveQuickfix() {
  const guestId = document.getElementById('modal-quickfix').dataset.guestId;
  const relationTypeId = document.getElementById('qf-sub').value || null;
  if (!relationTypeId) { alert('請選擇關係類別'); return; }

  const res = await fetch('/wedding/api/guests.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ csrf: CSRF, action: 'update_relation', id: guestId, relation_type_id: relationTypeId })
  });
  const r = await res.json();
  if (!r.ok) { alert(r.error); return; }

  closeModal('modal-quickfix');
  // 從目前被擋清單裡移除這位賓客，即時更新畫面，不用重整頁面
  currentBlocked.forEach(group => { group.guests = group.guests.filter(g => String(g.id) !== String(guestId)); });
  document.getElementById('blocked-resolved-banner').style.display = 'flex';
  document.getElementById('blocked-resolved-text').textContent = '已更新「' + document.getElementById('qf-guest-name').textContent + '」的關係';
  renderBlockedBody();
  loadTree(); // 背景同步分類列表上的使用人數徽章
}

async function postWhos(action, payload) {
  const res = await fetch('/wedding/api/whos.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify(Object.assign({ csrf: CSRF, action }, payload))
  });
  return res.json();
}

loadTree();
</script>
</div></div>
</body></html>
