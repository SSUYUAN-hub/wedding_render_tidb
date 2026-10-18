<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/push_config.php';
requireLogin();
requirePermission('seats');
$pageTitle = '座位安排';
$db  = getDB();
$wid = currentWeddingId();
$assignGuestId   = isset($_GET['assign_guest']) ? (int)$_GET['assign_guest'] : 0;
$assignGuestFrom = ($_GET['from'] ?? '') === 'checkin' ? 'checkin' : 'queue';
require_once __DIR__ . '/../includes/layout.php';
?>

<div class="topbar">
  <h2>座位安排</h2>
  <div class="topbar-actions">
    <?php if (isAdmin()): ?>
    <button class="select-toggle" id="table-select-toggle-btn" onclick="toggleTableSelectMode()"><i class="ti ti-checklist"></i> 多選</button>
    <button class="btn btn-primary" onclick="openAddTableModal()"><i class="ti ti-plus"></i> 新增桌位</button>
    <?php endif; ?>
  </div>
</div>

<div class="bulkbar" id="table-bulk-bar" style="display:none">
  <span>已選取 <b id="table-bulk-count">0</b> 桌</span>
  <button class="btn-link" onclick="toggleSelectAllTables()">全選</button>
  <button class="btn-del" onclick="bulkDeleteTables()"><i class="ti ti-trash"></i> 刪除已選取</button>
  <button class="btn-link" onclick="exitTableSelectMode()">取消</button>
</div>

<div class="content">
  <div class="push-banner" id="push-ios-banner" style="display:none">
    <div class="push-banner-icon"><i class="ti ti-device-mobile"></i></div>
    <div>
      <div class="push-banner-title">加入主畫面才能收到到場提醒通知</div>
      <div class="push-banner-steps">1. 點下方分享圖示 <i class="ti ti-share-2"></i>　2. 選「加入主畫面」　3. 用桌面上新出現的圖示重新打開這個網站</div>
    </div>
  </div>
  <div class="push-banner" id="push-enable-banner" style="display:none">
    <div class="push-banner-icon"><i class="ti ti-bell"></i></div>
    <div style="flex:1">
      <div class="push-banner-title">開啟到場未分配座位提醒</div>
      <div class="push-banner-steps">有賓客報到但還沒位置坐時，手機會立即跳出通知</div>
    </div>
    <button class="btn btn-primary btn-sm" onclick="enablePushNotify()">開啟提醒</button>
  </div>

  <div class="need-banner" id="need-banner" style="display:none">
    <i class="ti ti-bell-ringing"></i>
    <span><b id="need-banner-count">0</b> 位賓客已報到但尚未安排座位</span>
    <a href="/wedding/pages/seat_queue.php">查看名單</a>
  </div>

  <div class="pending-card" id="pending-card" style="display:none">
    <div class="pending-card-top">
      <div>
        <div class="pending-label"><i class="ti ti-pin"></i> 正在安排座位</div>
        <div class="pending-name" id="pending-name"></div>
        <div class="need-tags">
          <span class="tag tag-relation" id="pending-relation"></span>
          <span class="tag tag-count" id="pending-count"></span>
        </div>
      </div>
      <a onclick="cancelPendingAssign()" class="pending-cancel">取消</a>
    </div>
    <div class="pending-detail" id="pending-detail"></div>
    <div class="need-note" id="pending-note" style="display:none;margin-top:6px"><i class="ti ti-note"></i> <span id="pending-note-text"></span></div>
    <div class="pending-hint">請點下方要加入的桌位</div>
  </div>

  <div id="head-table-slot"></div>
  <div id="table-list" class="table-list"></div>
</div>

<!-- 新增桌位 Modal -->
<div class="modal-overlay" id="modal-add-table">
  <div class="modal">
    <h3>新增桌位</h3>
    <div class="form-group"><label>桌位名稱 *</label><input type="text" id="t-name" placeholder="例：I桌"></div>
    <div class="form-group"><label>座位數</label><input type="number" id="t-cap" value="10" min="1" max="30"></div>
    <div class="form-group"><label>新增位置</label>
      <select id="t-after"></select>
    </div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-add-table')">取消</button>
      <button class="btn btn-primary" onclick="saveTable()">儲存</button>
    </div>
  </div>
</div>

<!-- 修改桌位名稱 Modal -->
<div class="modal-overlay" id="modal-rename-table">
  <div class="modal">
    <h3>修改桌位設定</h3>
    <div class="form-group"><label>桌位名稱 *</label><input type="text" id="rename-table-input" placeholder="例：I桌"></div>
    <div class="form-group"><label>容量 *</label><input type="number" id="rename-table-capacity" min="1" style="width:100px"></div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-rename-table')">取消</button>
      <button class="btn btn-primary" onclick="saveRenameTable()">儲存</button>
    </div>
  </div>
</div>

<!-- 指派賓客 Modal -->
<div class="modal-overlay" id="modal-assign">
  <div class="modal">
    <h3 id="assign-title">指派賓客到此桌</h3>
    <div class="form-group">
      <label>搜尋賓客</label>
      <input type="text" id="assign-q" placeholder="輸入姓名..." oninput="searchAssign()">
    </div>
    <div id="assign-results" style="max-height:280px;overflow-y:auto"></div>
    <div class="modal-footer"><button class="btn" onclick="closeModal('modal-assign')">關閉</button></div>
  </div>
</div>

<!-- 確認加入座位 Modal -->
<div class="modal-overlay" id="modal-confirm-join">
  <div class="modal">
    <h3>確認加入座位</h3>
    <div id="confirm-join-sub" style="font-size:12px;color:#8A7D6A;margin-bottom:14px"></div>
    <div id="confirm-join-body"></div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-confirm-join')">取消</button>
      <button class="btn btn-primary" onclick="doJoin()">確認加入</button>
    </div>
  </div>
</div>

<!-- 指定主桌賓客 Modal -->
<div class="modal-overlay" id="modal-head-table-search">
  <div class="modal">
    <h3><i class="ti ti-crown" style="color:#C9A24A"></i> 指定主桌賓客</h3>
    <div class="form-group">
      <label>搜尋賓客</label>
      <input type="text" id="head-search-q" placeholder="輸入姓名..." oninput="searchHeadTableGuests()">
    </div>
    <div id="head-search-results" style="max-height:280px;overflow-y:auto"></div>
    <div class="modal-footer"><button class="btn" onclick="closeModal('modal-head-table-search')">關閉</button></div>
  </div>
</div>

<!-- 調整主桌人數 Modal -->
<div class="modal-overlay" id="modal-head-table-edit">
  <div class="modal">
    <h3 id="head-edit-title">調整主桌人數</h3>
    <div class="form-group">
      <label>主桌人數（最多 <span id="head-edit-max"></span> 人）</label>
      <input type="number" id="head-edit-count" min="1">
    </div>
    <div class="modal-footer">
      <button class="btn" onclick="closeModal('modal-head-table-edit')">取消</button>
      <button class="btn btn-primary" onclick="saveHeadTableEdit()">儲存</button>
    </div>
  </div>
</div>

<!-- 已報到但尚未安排座位的通知 -->
<div class="modal-overlay" id="modal-seat-notify">
  <div class="modal">
    <h3><i class="ti ti-bell-ringing"></i> 有賓客已報到但尚未安排座位</h3>
    <div id="seat-notify-list" style="margin:14px 0"></div>
    <div class="modal-footer" style="flex-direction:column;gap:8px">
      <a href="/wedding/pages/seat_queue.php" class="btn btn-primary" style="width:100%;justify-content:center">前往待分配名單</a>
      <button class="btn" onclick="closeModal('modal-seat-notify')" style="width:100%;justify-content:center">我知道了</button>
    </div>
  </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/Sortable/1.15.2/Sortable.min.js"></script>
<script>
const CSRF = <?= json_encode(csrfToken()) ?>;
const IS_ADMIN = <?= json_encode(isAdmin()) ?>; // 桌次結構（新增/改名/刪除/排序）限最高權限，跟座位安排權限分開
const PENDING_GUEST_ID   = <?= json_encode($assignGuestId) ?>;
const PENDING_GUEST_FROM = <?= json_encode($assignGuestFrom) ?>;
const VAPID_PUBLIC_KEY = <?= json_encode(wp_push_public_key()) ?>;

let activeTableId   = null;
let activeTableName = '';
let activeCapacity  = 0;
let activeFilled    = 0;
let activeBabySeats = 0;

// 嬰兒座椅佔位懲罰：第一張不佔名額，第二張起每多一張再多佔 1 個（容量本身不變，需與 api/seats.php 的 babySeatPenalty 保持一致）
function babySeatPenalty(babySeats) {
  return Math.max(0, babySeats - 1);
}
let pendingGuest       = null;
let pendingGuestSource = null; // 'checkin'：從報到頁面待分配按鈕進來／'queue'：從待分配座位頁面點指派座位進來

let expandedTables   = new Set();
let tableGuestsCache = {};

function esc(s){ return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
// 扣掉已經指定去主桌的人數後，這筆賓客資料還需要在一般座位安排裡占用的人數
function seatableOf(g){
  const v = (g.seatable_headcount !== undefined && g.seatable_headcount !== null) ? g.seatable_headcount : g.headcount;
  return parseInt(v) || 0;
}

async function loadPendingGuest() {
  if (!PENDING_GUEST_ID) return;
  const res  = await fetch(`/wedding/api/guests.php?id=${PENDING_GUEST_ID}`);
  const data = await res.json();
  if (!data.ok) { alert(data.error || '找不到這位賓客'); return; }
  pendingGuest = data.data;
  pendingGuestSource = PENDING_GUEST_FROM;
  renderPendingCard();
  loadSeats();
}

function renderPendingCard() {
  const g = pendingGuest;
  document.getElementById('pending-card').style.display = 'block';
  document.getElementById('pending-name').textContent = g.name;
  document.getElementById('pending-relation').textContent = g.relation || '關係未填寫';
  const pendingHeadNote = (parseInt(g.head_table_count) > 0) ? `（另 ${g.head_table_count} 人在主桌）` : '';
  document.getElementById('pending-count').textContent = seatableOf(g) + ' 人' + pendingHeadNote;

  let mealLabel = '葷食';
  if (g.meal_pref === 'vegetarian') mealLabel = '素食';
  else if (g.meal_pref === 'mixed') mealLabel = `葷 ${g.meat_count||0} 人／素 ${g.veg_count||0} 人`;
  const babyLabel = g.baby_seat == '1' ? `嬰兒座椅 ${g.baby_seat_count || 1} 張` : '';

  document.getElementById('pending-detail').innerHTML =
    (g.phone ? `<div><i class="ti ti-phone"></i> ${esc(g.phone)}</div>` : '') +
    `<div><i class="ti ti-toolbar"></i> ${mealLabel}</div>` +
    (babyLabel ? `<div><i class="ti ti-baby-carriage"></i> ${babyLabel}</div>` : '');

  const noteRow = document.getElementById('pending-note');
  if (g.note) {
    noteRow.style.display = 'flex';
    document.getElementById('pending-note-text').textContent = g.note;
  } else {
    noteRow.style.display = 'none';
  }
}

function cancelPendingAssign() {
  pendingGuest = null;
  pendingGuestSource = null;
  document.getElementById('pending-card').style.display = 'none';
  history.replaceState(null, '', '/wedding/pages/seats.php');
  loadSeats();
}

async function loadSeats() {
  const res  = await fetch('/wedding/api/seats.php');
  const data = await res.json();
  if (!data.ok) return;
  renderTableList(data.data);
}

let lastTablesData   = [];
let tableSelectMode  = false;
let selectedTableIds = new Set();
let tableSortable    = null;

function renderTableList(tables) {
  lastTablesData = tables; // 完整清單（含主桌），給展開/收合等需要用 id 查表的地方用
  const headTable    = tables.find(t => parseInt(t.is_head_table) === 1);
  const normalTables = tables.filter(t => parseInt(t.is_head_table) !== 1);

  renderHeadTableSlot(headTable);

  const list = document.getElementById('table-list');
  if (!normalTables.length) {
    list.innerHTML = '<div style="padding:24px;color:#8A7D6A;font-size:13px;text-align:center">尚無桌位，請先新增</div>';
  } else {
    list.innerHTML = normalTables.map(function(t){
      const filled    = parseInt(t.filled) || 0;
      const capacity  = parseInt(t.capacity) || 0;
      const babySeats = parseInt(t.baby_seats) || 0;
      const effFilled = filled + babySeatPenalty(babySeats);
      const pct       = capacity > 0 ? Math.min(100, Math.round(effFilled / capacity * 100)) : 0;
      const full      = effFilled >= capacity;
      const isOpen    = expandedTables.has(t.id);
      const babyMeta  = babySeats > 0 ? `（嬰兒座椅 ${babySeats} 張）` : '';

      let controlHtml;
      if (pendingGuest) {
        const pendingSeatable = seatableOf(pendingGuest);
        const pendingBaby  = pendingGuest.baby_seat == '1' ? (parseInt(pendingGuest.baby_seat_count) || 1) : 0;
        const hypEffFilled = filled + babySeatPenalty(babySeats + pendingBaby);
        const remaining    = capacity - hypEffFilled;
        const canFit = remaining >= pendingSeatable;
        const btnClass = canFit ? 'add-btn' : 'add-btn disabled';
        const btnLabel = canFit ? ('加入' + esc(t.name)) : '位置不足';
        const btnClick = canFit
          ? `pickTableForPending(${t.id},'${esc(t.name)}',${capacity},${filled},${babySeats})`
          : `alert('此桌剩餘位置不足，無法加入')`;
        controlHtml = `<button class="${btnClass}" onclick="event.stopPropagation(); ${btnClick}">${btnLabel}</button>`;
      } else {
        controlHtml = `<div class="add-icon" onclick="event.stopPropagation(); openAssignForTable(${t.id},'${esc(t.name)}',${capacity},${filled},${babySeats})"><i class="ti ti-plus"></i></div>`;
      }

      const leadIcon = tableSelectMode
        ? `<input type="checkbox" class="bulk-chk" ${selectedTableIds.has(t.id) ? 'checked' : ''} onclick="event.stopPropagation()" onchange="toggleTableSelect(${t.id}, this)">`
        : `<i class="ti ti-grip-vertical drag-handle" onclick="event.stopPropagation()"></i>`;
      const deleteIcon = IS_ADMIN ? `<i class="ti ti-trash tname-edit" onclick="event.stopPropagation(); deleteTable(${t.id}, '${esc(t.name)}')"></i>` : '';

      return `<div class="table-row" data-id="${t.id}">
        <div class="table-row-head${isOpen ? ' open' : ''}" onclick="toggleRow(${t.id})">
          ${leadIcon}
          <i class="ti ti-chevron-right chev"></i>
          <div class="table-row-main">
            <div class="tname">${esc(t.name)}${IS_ADMIN ? `<i class="ti ti-pencil tname-edit" onclick="event.stopPropagation(); openRenameTable(${t.id}, '${esc(t.name)}', ${capacity})"></i>` : ''}${deleteIcon}${full ? ' <span style="color:#B23A22;font-size:11px">已滿</span>' : ''}</div>
            <div class="tmeta">${effFilled} / ${capacity} 位・${t.guest_count} 組賓客${babyMeta}</div>
            <div class="tfill-bar-track"><div class="tfill-bar" style="width:${pct}%;${full?'background:#B23A22':''}"></div></div>
          </div>
          ${controlHtml}
        </div>
        <div class="table-row-body${isOpen ? ' open' : ''}" id="table-body-${t.id}"></div>
      </div>`;
    }).join('');
  }

  expandedTables.forEach(function(id){
    const t = tables.find(x => x.id === id);
    if (t && parseInt(t.is_head_table) === 1) loadHeadTableGuests(id);
    else loadTableGuests(id);
  });
  setupTableSortable();
}

// 主桌固定排在最上面、獨立於一般桌次的拖曳排序清單之外（不能被拖曳、不能被刪除、不能被多選），
// 只能展開查看/指定主桌賓客，名稱可以用跟一般桌次一樣的「改名」功能修改
function renderHeadTableSlot(t) {
  const slot = document.getElementById('head-table-slot');
  if (!t) { slot.innerHTML = ''; return; } // migration 還沒執行，資料庫還沒有主桌資料時先不顯示

  const filled   = parseInt(t.filled) || 0;
  const capacity = parseInt(t.capacity) || 0;
  const pct      = capacity > 0 ? Math.min(100, Math.round(filled / capacity * 100)) : 0;
  const full     = filled >= capacity;
  const isOpen   = expandedTables.has(t.id);

  slot.innerHTML = `<div class="table-row head-table" data-id="${t.id}">
    <div class="table-row-head${isOpen ? ' open' : ''}" onclick="toggleRow(${t.id})">
      <i class="ti ti-chevron-right chev"></i>
      <div class="table-row-main">
        <div class="tname"><i class="ti ti-crown crown-icon"></i> ${esc(t.name)}${IS_ADMIN ? `<i class="ti ti-pencil tname-edit" onclick="event.stopPropagation(); openRenameTable(${t.id}, '${esc(t.name)}', ${capacity})"></i>` : ''}${full ? ' <span style="color:#B23A22;font-size:11px">已滿</span>' : ''}</div>
        <div class="tmeta">${filled} / ${capacity} 位・${t.guest_count} 組賓客（含新郎新娘）</div>
        <div class="tfill-bar-track"><div class="tfill-bar" style="width:${pct}%;${full?'background:#B23A22':''}"></div></div>
      </div>
    </div>
    <div class="table-row-body${isOpen ? ' open' : ''}" id="table-body-${t.id}"></div>
  </div>`;
}

let seatedSelections = {};

function renderSeatedListHtml(tableId, guests) {
  if (!guests.length) return '<div style="padding:12px 14px;font-size:12px;color:#8A7D6A">此桌尚無賓客</div>';
  const sel = seatedSelections[tableId] || new Set();
  const rows = guests.map(function(g){
    const babyTag = g.baby_seat == '1'
      ? `<span class="baby-tag"><i class="ti ti-baby-carriage"></i>嬰兒座椅 ${parseInt(g.baby_seat_count) || 1} 張</span>`
      : '';
    const headBadge = (parseInt(g.head_table_count) > 0)
      ? `<span class="head-count-chip"><i class="ti ti-crown"></i> 另${g.head_table_count}人在主桌</span>`
      : '';
    const checked = sel.has(g.id);
    return `<div class="seated-item">
      <input type="checkbox" class="bulk-chk" ${checked ? 'checked' : ''} onchange="toggleSeatedSelect(${tableId}, ${g.id}, this)">
      <span style="flex:1">${esc(g.name)}（${seatableOf(g)} 人）${babyTag}${headBadge}</span>
      <button onclick="unassign(${g.id})">移出</button>
    </div>`;
  }).join('');
  return rows + `<div class="inline-bulk" id="seated-bulk-${tableId}" style="display:${sel.size > 0 ? 'flex' : 'none'}">
    <span>已選取 <b id="seated-bulk-count-${tableId}">${sel.size}</b> 位</span>
    <button onclick="bulkUnassignSeated(${tableId})">移出已選取</button>
  </div>`;
}

// ---- 主桌展開列表 ----

async function loadHeadTableGuests(id) {
  const res  = await fetch('/wedding/api/seats.php?head_table_guests=1');
  const data = await res.json();
  if (!data.ok) return;
  const body = document.getElementById(`table-body-${id}`);
  if (body) body.innerHTML = renderHeadTableBodyHtml(id, data.data);
}

function renderHeadTableBodyHtml(tableId, guests) {
  const rows = guests.map(function(g){
    return `<div class="seated-item">
      <span style="flex:1">${esc(g.name)}<span class="head-count-chip"><i class="ti ti-crown"></i> 主桌 ${g.head_table_count} 人</span></span>
      <span>
        <i class="ti ti-pencil head-mini-icon" title="調整人數" onclick="openHeadTableEdit(${g.id}, '${esc(g.name)}', ${g.head_table_count}, ${g.headcount})"></i>
        <i class="ti ti-x head-mini-icon danger" title="移出主桌" onclick="removeHeadTableGuest(${g.id})"></i>
      </span>
    </div>`;
  }).join('');
  return `<div class="pinned-row"><i class="ti ti-crown crown-icon"></i> 新郎<span class="pinned-fixed">固定座位</span></div>`
    + `<div class="pinned-row"><i class="ti ti-crown crown-icon"></i> 新娘<span class="pinned-fixed">固定座位</span></div>`
    + rows
    + `<div style="padding:10px 14px"><button class="btn btn-sm btn-primary" onclick="openHeadTableSearch(${tableId})"><i class="ti ti-user-plus"></i> 指定主桌賓客</button></div>`;
}

function toggleSeatedSelect(tableId, guestId, cb) {
  if (!seatedSelections[tableId]) seatedSelections[tableId] = new Set();
  const sel = seatedSelections[tableId];
  if (cb.checked) sel.add(guestId); else sel.delete(guestId);
  const bar = document.getElementById(`seated-bulk-${tableId}`);
  if (bar) {
    bar.style.display = sel.size > 0 ? 'flex' : 'none';
    document.getElementById(`seated-bulk-count-${tableId}`).textContent = sel.size;
  }
}

async function bulkUnassignSeated(tableId) {
  const sel = seatedSelections[tableId];
  if (!sel || !sel.size) return;
  if (!confirm(`確定要把這 ${sel.size} 位賓客移出這桌嗎？`)) return;
  const res = await fetch('/wedding/api/seats.php', {
    method:'POST',
    headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},
    body: JSON.stringify({csrf:CSRF, action:'bulk_unassign', ids:Array.from(sel)})
  });
  const r = await res.json();
  if (r.ok) {
    delete seatedSelections[tableId];
    loadSeats();
    loadNeedSeatList();
  } else alert(r.error);
}

async function loadTableGuests(id) {
  const res  = await fetch(`/wedding/api/seats.php?table_id=${id}`);
  const data = await res.json();
  if (!data.ok) return;
  tableGuestsCache[id] = data.data;
  const body = document.getElementById(`table-body-${id}`);
  if (body) body.innerHTML = renderSeatedListHtml(id, data.data);
}

function toggleRow(id) {
  if (expandedTables.has(id)) {
    expandedTables.delete(id);
  } else {
    expandedTables.add(id);
    const t = lastTablesData.find(x => x.id === id);
    if (t && parseInt(t.is_head_table) === 1) loadHeadTableGuests(id);
    else loadTableGuests(id);
  }
  const row  = document.querySelector(`.table-row[data-id="${id}"]`);
  if (!row) return;
  row.querySelector('.table-row-head').classList.toggle('open');
  row.querySelector('.table-row-body').classList.toggle('open');
}

async function unassign(guestId) {
  const res = await fetch('/wedding/api/seats.php', {
    method:'POST',
    headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},
    body: JSON.stringify({csrf:CSRF, action:'unassign', guest_id:guestId})
  });
  const r = await res.json();
  if (r.ok) { loadSeats(); loadNeedSeatList(); }
  else alert(r.error);
}

function openAssignForTable(id, name, capacity, filled, babySeats) {
  activeTableId   = id;
  activeTableName = name;
  activeCapacity  = capacity;
  activeFilled    = filled;
  activeBabySeats = babySeats || 0;
  document.getElementById('assign-title').textContent = '指派賓客到 ' + name;
  document.getElementById('assign-q').value = '';
  document.getElementById('assign-results').innerHTML = '';
  openModal('modal-assign');
}

function pickTableForPending(id, name, capacity, filled, babySeats) {
  activeTableId   = id;
  activeTableName = name;
  activeCapacity  = capacity;
  activeFilled    = filled;
  activeBabySeats = babySeats || 0;
  openConfirmJoin();
}

function openConfirmJoin() {
  if (!pendingGuest || !activeTableId) return;
  const g = pendingGuest;
  const eventLabel = g.event_type === 'full' ? '證婚＋晚宴' : '僅晚宴';
  let mealLabel = '葷食';
  if (g.meal_pref === 'vegetarian') mealLabel = '素食';
  else if (g.meal_pref === 'mixed') mealLabel = `葷 ${g.meat_count||0} 人／素 ${g.veg_count||0} 人`;
  const babyLabel = g.baby_seat == '1' ? `${g.baby_seat_count || 1} 張` : '不需要';

  document.getElementById('confirm-join-sub').textContent =
    `把「${g.name}」（${seatableOf(g)} 人）加入 ${activeTableName}`;
  document.getElementById('confirm-join-body').innerHTML =
    `<div class="detail-row"><span class="detail-label">關係</span><span class="detail-value">${esc(g.relation || '—')}</span></div>` +
    `<div class="detail-row"><span class="detail-label">電話</span><span class="detail-value">${esc(g.phone || '—')}</span></div>` +
    `<div class="detail-row"><span class="detail-label">活動類型</span><span class="detail-value">${eventLabel}</span></div>` +
    `<div class="detail-row"><span class="detail-label">餐點</span><span class="detail-value">${mealLabel}</span></div>` +
    `<div class="detail-row"><span class="detail-label">嬰兒座椅</span><span class="detail-value">${babyLabel}</span></div>` +
    `<div class="detail-row"><span class="detail-label">備註</span><span class="detail-value">${esc(g.note || '—')}</span></div>`;
  openModal('modal-confirm-join');
}

async function doJoin() {
  if (!pendingGuest || !activeTableId) return;
  const res = await fetch('/wedding/api/seats.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify({ csrf: CSRF, action: 'assign', guest_id: pendingGuest.id, table_id: activeTableId })
  });
  const r = await res.json();
  if (!r.ok) { alert(r.error); return; }
  closeModal('modal-confirm-join');

  if (pendingGuestSource === 'checkin') {
    alert(`已將「${pendingGuest.name}」加入 ${activeTableName}，將返回現場報到頁面`);
    location.href = '/wedding/pages/checkin.php';
    return;
  }

  const assignedName = pendingGuest.name;
  pendingGuest = null;
  pendingGuestSource = null;
  document.getElementById('pending-card').style.display = 'none';
  history.replaceState(null, '', '/wedding/pages/seats.php');
  loadSeats();
  loadNeedSeatList();
  alert(`已將「${assignedName}」加入 ${activeTableName}`);
}

async function searchAssign() {
  const q   = document.getElementById('assign-q').value.trim();
  if (!q) { document.getElementById('assign-results').innerHTML = ''; return; }
  const res  = await fetch(`/wedding/api/seats.php?unassigned=1&q=${encodeURIComponent(q)}`);
  const data = await res.json();
  if (!data.ok) return;

  document.getElementById('assign-results').innerHTML = data.data.length
    ? data.data.map(g => {
        const gSeatable     = seatableOf(g);
        const gBaby        = g.baby_seat == '1' ? (parseInt(g.baby_seat_count) || 1) : 0;
        const hypEffFilled = activeFilled + babySeatPenalty(activeBabySeats + gBaby);
        const remaining    = activeCapacity - hypEffFilled;
        const canFit = gSeatable <= remaining;
        return `<div style="display:flex;align-items:center;justify-content:space-between;padding:10px 0;border-bottom:.5px solid #E6DCC8">
          <div>
            <strong style="font-weight:500">${esc(g.name)}</strong>
            <span class="badge badge-purple" style="margin-left:8px">${gSeatable} 人</span>
            ${!canFit ? '<span style="font-size:11px;color:#B23A22;margin-left:6px">位置不足</span>' : ''}
          </div>
          ${canFit
            ? `<button class="btn btn-sm btn-primary" onclick="assign(${g.id})">指派</button>`
            : `<button class="btn btn-sm" disabled style="opacity:.4;cursor:not-allowed">無法指派</button>`
          }
        </div>`;
      }).join('')
    : '<div style="padding:12px;color:#8A7D6A;font-size:13px">找不到未分配的賓客</div>';
}

async function assign(guestId) {
  const res = await fetch('/wedding/api/seats.php', {
    method:'POST',
    headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},
    body: JSON.stringify({csrf:CSRF, action:'assign', guest_id:guestId, table_id:activeTableId})
  });
  const r = await res.json();
  if (r.ok) {
    const gRes  = await fetch(`/wedding/api/seats.php?table_id=${activeTableId}`);
    const gData = await gRes.json();
    if (gData.ok) {
      activeFilled = gData.data.reduce((s,g) => s + seatableOf(g), 0);
      activeBabySeats = gData.data.reduce((s,g) => s + (g.baby_seat == '1' ? (parseInt(g.baby_seat_count) || 1) : 0), 0);
      tableGuestsCache[activeTableId] = gData.data;
      const body = document.getElementById(`table-body-${activeTableId}`);
      if (body) body.innerHTML = renderSeatedListHtml(activeTableId, gData.data);
    }
    loadSeats();
    loadNeedSeatList();
    searchAssign();
  } else alert(r.error);
}

let renamingTableId = null;
let headTableTargetId   = null; // 目前在哪一桌展開「指定主桌賓客」搜尋視窗
let headTableEditGuestId = null; // 目前在調整哪位賓客的主桌人數

function openRenameTable(id, name, capacity) {
  renamingTableId = id;
  document.getElementById('rename-table-input').value = name;
  document.getElementById('rename-table-capacity').value = capacity;
  openModal('modal-rename-table');
}

async function saveRenameTable() {
  const name = document.getElementById('rename-table-input').value.trim();
  const capacity = parseInt(document.getElementById('rename-table-capacity').value);
  if (!name) { alert('請輸入桌位名稱'); return; }
  if (!capacity || capacity < 1) { alert('請輸入容量'); return; }
  const res = await fetch('/wedding/api/seats.php', {
    method:'POST',
    headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},
    body: JSON.stringify({csrf:CSRF, action:'rename_table', table_id:renamingTableId, name, capacity})
  });
  const r = await res.json();
  if (r.ok) { closeModal('modal-rename-table'); loadSeats(); }
  else alert(r.error);
}

// ---- 主桌：設定/取消、指定賓客、調整人數、移除 ----

function openHeadTableSearch(tableId) {
  headTableTargetId = tableId;
  document.getElementById('head-search-q').value = '';
  document.getElementById('head-search-results').innerHTML = '';
  openModal('modal-head-table-search');
}

async function searchHeadTableGuests() {
  const q = document.getElementById('head-search-q').value.trim();
  if (!q) { document.getElementById('head-search-results').innerHTML = ''; return; }
  const res  = await fetch(`/wedding/api/seats.php?head_table_search=1&q=${encodeURIComponent(q)}`);
  const data = await res.json();
  if (!data.ok) return;

  document.getElementById('head-search-results').innerHTML = data.data.length
    ? data.data.map(g => {
        const whereLabel = g.table_name ? `已在${esc(g.table_name)}` : '尚未安排座位';
        return `<div class="head-search-row">
          <div>${esc(g.name)} <small>人數 ${g.headcount}・${whereLabel}</small></div>
          <input type="number" class="head-count-input" id="head-count-input-${g.id}" value="1" min="1" max="${g.headcount}">
          <button class="btn btn-sm btn-primary" onclick="assignHeadTableGuest(${g.id})">指定</button>
        </div>`;
      }).join('')
    : '<div style="padding:12px;color:#8A7D6A;font-size:13px">找不到可以指定的賓客</div>';
}

async function assignHeadTableGuest(gid) {
  const input = document.getElementById(`head-count-input-${gid}`);
  const count = parseInt(input ? input.value : '0') || 0;
  if (count < 1) { alert('人數至少 1 人'); return; }
  const res = await fetch('/wedding/api/seats.php', {
    method:'POST',
    headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},
    body: JSON.stringify({csrf:CSRF, action:'assign_head_table_guest', guest_id:gid, count})
  });
  const r = await res.json();
  if (r.ok) {
    closeModal('modal-head-table-search');
    loadSeats();
    loadNeedSeatList();
    if (headTableTargetId) loadHeadTableGuests(headTableTargetId);
  } else alert(r.error);
}

function openHeadTableEdit(gid, name, current, max) {
  headTableEditGuestId = gid;
  document.getElementById('head-edit-title').textContent = `調整「${name}」在主桌的人數`;
  document.getElementById('head-edit-max').textContent = max;
  const input = document.getElementById('head-edit-count');
  input.value = current;
  input.max = max;
  openModal('modal-head-table-edit');
}

function refreshOpenHeadTables() {
  expandedTables.forEach(function(id){
    const t = lastTablesData.find(x => x.id === id);
    if (t && parseInt(t.is_head_table) === 1) loadHeadTableGuests(id);
  });
}

async function saveHeadTableEdit() {
  const count = parseInt(document.getElementById('head-edit-count').value) || 0;
  if (count < 1) { alert('人數至少 1 人'); return; }
  const res = await fetch('/wedding/api/seats.php', {
    method:'POST',
    headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},
    body: JSON.stringify({csrf:CSRF, action:'assign_head_table_guest', guest_id:headTableEditGuestId, count})
  });
  const r = await res.json();
  if (r.ok) {
    closeModal('modal-head-table-edit');
    loadSeats();
    loadNeedSeatList();
    refreshOpenHeadTables();
  } else alert(r.error);
}

async function removeHeadTableGuest(gid) {
  if (!confirm('確定要把這位賓客移出主桌嗎？')) return;
  const res = await fetch('/wedding/api/seats.php', {
    method:'POST',
    headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},
    body: JSON.stringify({csrf:CSRF, action:'remove_head_table_guest', guest_id:gid})
  });
  const r = await res.json();
  if (r.ok) {
    loadSeats();
    loadNeedSeatList();
    refreshOpenHeadTables();
  } else alert(r.error);
}

function openAddTableModal() {
  const sel = document.getElementById('t-after');
  let opts = '<option value="">最後面（預設）</option><option value="0">最前面</option>';
  // 主桌固定排最前面，不是「新增位置」可以插入的對象，這裡的選項排除主桌
  opts += lastTablesData.filter(t => parseInt(t.is_head_table) !== 1)
    .map(t => `<option value="${t.id}">在 ${esc(t.name)} 之後</option>`).join('');
  sel.innerHTML = opts;
  openModal('modal-add-table');
}

async function saveTable() {
  const name = document.getElementById('t-name').value.trim();
  if (!name) { alert('請輸入桌位名稱'); return; }
  const afterVal = document.getElementById('t-after').value;
  const res = await fetch('/wedding/api/seats.php', {
    method:'POST',
    headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},
    body: JSON.stringify({
      csrf:CSRF, action:'create_table', name,
      capacity: parseInt(document.getElementById('t-cap').value)||10,
      after_table_id: afterVal === '' ? null : parseInt(afterVal),
    })
  });
  const r = await res.json();
  if (r.ok) { closeModal('modal-add-table'); loadSeats(); document.getElementById('t-name').value=''; }
  else alert(r.error);
}

function setupTableSortable() {
  const list = document.getElementById('table-list');
  if (!list) return;
  if (tableSortable) { tableSortable.destroy(); tableSortable = null; }
  if (typeof Sortable === 'undefined' || !IS_ADMIN) return;
  tableSortable = Sortable.create(list, {
    handle: '.drag-handle',
    animation: 150,
    disabled: tableSelectMode,
    onEnd: async function() {
      const ids = Array.from(list.querySelectorAll('.table-row')).map(el => parseInt(el.dataset.id));
      const res = await fetch('/wedding/api/seats.php', {
        method:'POST',
        headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},
        body: JSON.stringify({csrf:CSRF, action:'reorder_tables', ids})
      });
      const r = await res.json();
      if (!r.ok) { alert(r.error); loadSeats(); }
    }
  });
}

function toggleTableSelectMode() {
  tableSelectMode = !tableSelectMode;
  selectedTableIds.clear();
  document.getElementById('table-select-toggle-btn')?.classList.toggle('active', tableSelectMode);
  updateTableBulkBar();
  loadSeats();
}

function exitTableSelectMode() {
  tableSelectMode = false;
  selectedTableIds.clear();
  document.getElementById('table-select-toggle-btn')?.classList.remove('active');
  updateTableBulkBar();
  loadSeats();
}

function toggleTableSelect(id, cb) {
  if (cb.checked) selectedTableIds.add(id); else selectedTableIds.delete(id);
  updateTableBulkBar();
}

function toggleSelectAllTables() {
  // 主桌不能被刪除，全選時排除主桌
  const allIds = lastTablesData.filter(t => parseInt(t.is_head_table) !== 1).map(t => t.id);
  const allSelected = allIds.length > 0 && allIds.every(id => selectedTableIds.has(id));
  if (allSelected) selectedTableIds.clear();
  else allIds.forEach(id => selectedTableIds.add(id));
  loadSeats();
}

function updateTableBulkBar() {
  const bar = document.getElementById('table-bulk-bar');
  document.getElementById('table-bulk-count').textContent = selectedTableIds.size;
  bar.style.display = (tableSelectMode && selectedTableIds.size > 0) ? 'flex' : 'none';
}

async function deleteTable(id, name) {
  // 刪除桌次：有賓客的桌次不再擋下來，直接在確認視窗說明會一併移出，一個動作同時完成移出並刪除
  const t = lastTablesData.find(x => x.id === id);
  const guestCount = t ? (parseInt(t.guest_count) || 0) : 0;
  const msg = guestCount > 0
    ? `「${name}」目前還有 ${guestCount} 組賓客，刪除後這些賓客會變成「待分配座位」，之後可以再安排。確定要移出並刪除嗎？`
    : `確定要刪除「${name}」嗎？`;
  if (!confirm(msg)) return;
  const res = await fetch('/wedding/api/seats.php', {
    method:'POST',
    headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},
    body: JSON.stringify({csrf:CSRF, action:'delete_table', table_id:id})
  });
  const r = await res.json();
  if (r.ok) loadSeats();
  else alert(r.error);
}

async function bulkDeleteTables() {
  if (!selectedTableIds.size) return;
  // 批次刪除：同樣不擋，有賓客的桌次會一併移出，確認訊息先算出總共會移出幾位
  const selectedTables = lastTablesData.filter(t => selectedTableIds.has(t.id));
  const totalGuests = selectedTables.reduce((sum, t) => sum + (parseInt(t.guest_count) || 0), 0);
  const msg = totalGuests > 0
    ? `確定要刪除這 ${selectedTableIds.size} 桌嗎？其中共有 ${totalGuests} 組賓客會一併移出，變成「待分配座位」，之後可以再安排。`
    : `確定要刪除這 ${selectedTableIds.size} 桌嗎？`;
  if (!confirm(msg)) return;
  const res = await fetch('/wedding/api/seats.php', {
    method:'POST',
    headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},
    body: JSON.stringify({csrf:CSRF, action:'bulk_delete_tables', ids:Array.from(selectedTableIds)})
  });
  const r = await res.json();
  if (r.ok) {
    let msg2 = `已刪除 ${r.data.deleted.length} 桌。`;
    if (r.data.unassigned > 0) msg2 += `共移出 ${r.data.unassigned} 組賓客，變成待分配座位。`;
    alert(msg2);
    exitTableSelectMode();
  } else alert(r.error);
}

function openModal(id){ document.getElementById(id).classList.add('open'); }
function closeModal(id){ document.getElementById(id).classList.remove('open'); }

// ---- 到場未分配座位推播通知 ----
let seatNotifyShown = false;

function urlBase64ToUint8Array(base64String) {
  const padding = '='.repeat((4 - base64String.length % 4) % 4);
  const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
  const rawData = atob(base64);
  const outputArray = new Uint8Array(rawData.length);
  for (let i = 0; i < rawData.length; i++) outputArray[i] = rawData.charCodeAt(i);
  return outputArray;
}

async function initPushNotify() {
  if (!VAPID_PUBLIC_KEY) return; // 伺服器端推播停用：不顯示任何提醒橫幅
  if (!('serviceWorker' in navigator) || !('PushManager' in window)) return; // 瀏覽器不支援就不顯示任何東西

  const isIOS = /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream;
  const isStandalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;

  if (isIOS && !isStandalone) {
    document.getElementById('push-ios-banner').style.display = 'flex';
    return;
  }

  try {
    const reg = await navigator.serviceWorker.register('/wedding/sw.js');
    const existing = await reg.pushManager.getSubscription();
    if (!existing && Notification.permission !== 'denied') {
      document.getElementById('push-enable-banner').style.display = 'flex';
    }
  } catch (e) { /* 不影響頁面其他功能 */ }
}

async function enablePushNotify() {
  try {
    const perm = await Notification.requestPermission();
    if (perm !== 'granted') { alert('沒有允許通知的話無法收到提醒，之後可以在瀏覽器設定裡重新開啟'); return; }

    const reg = await navigator.serviceWorker.ready;
    const sub = await reg.pushManager.subscribe({
      userVisibleOnly: true,
      applicationServerKey: urlBase64ToUint8Array(VAPID_PUBLIC_KEY)
    });

    await fetch('/wedding/api/push_subscribe.php', {
      method: 'POST',
      headers: {'Content-Type':'application/json','X-CSRF-Token':CSRF},
      body: JSON.stringify({csrf:CSRF, action:'subscribe', subscription: sub.toJSON()})
    });

    document.getElementById('push-enable-banner').style.display = 'none';
  } catch (e) {
    alert('開啟通知失敗，請稍後再試一次');
  }
}

async function loadNeedSeatList() {
  const res = await fetch('/wedding/api/seats.php?need_seat=1');
  const data = await res.json();
  if (!data.ok) return;

  renderSeatNeedBanner(data.data.length);

  if (!data.data.length) return;
  document.getElementById('seat-notify-list').innerHTML = data.data.map(function(g){
    return '<div class="notify-item"><span>' + esc(g.name) + '</span><span style="color:#8A7D6A;font-size:12px">' +
      esc(g.checked_in_at || '') + ' 報到</span></div>';
  }).join('');
  if (!seatNotifyShown && !PENDING_GUEST_ID) {
    seatNotifyShown = true;
    openModal('modal-seat-notify');
  }
}

function renderSeatNeedBanner(count) {
  const banner = document.getElementById('need-banner');
  if (!count) { banner.style.display = 'none'; return; }
  banner.style.display = 'flex';
  document.getElementById('need-banner-count').textContent = count;
}

loadSeats();
loadPendingGuest();
initPushNotify();
loadNeedSeatList();
</script>
</div></div>
</body></html>
