<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/push_config.php';
requireLogin();
requirePermission('seats');
$pageTitle = '座位安排';
$db  = getDB();
$wid = currentWeddingId();
$canSeatEdit     = hasSeatEditPermission(); // G37：沒有編輯權限時座位頁唯讀
$assignGuestId   = ($canSeatEdit && isset($_GET['assign_guest'])) ? (int)$_GET['assign_guest'] : 0;
$assignGuestFrom = ($_GET['from'] ?? '') === 'checkin' ? 'checkin' : 'queue';
require_once __DIR__ . '/../includes/layout.php';
?>

<div class="topbar">
  <h2>座位安排</h2>
  <div class="topbar-actions">
    <button class="select-toggle" type="button" onclick="window.open('/wedding/pages/seats_print.php', '_blank', 'noopener')"><i class="ti ti-printer"></i> 輸出總表</button>
    <button class="select-toggle" type="button" onclick="openMapExport()"><i class="ti ti-map"></i> 輸出場地圖</button>
    <?php if (isAdmin()): ?>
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
<?php if (!$canSeatEdit): ?>
<div class="seat-readonly-note" style="display:flex;align-items:center;gap:6px;margin:0 0 12px;padding:9px 14px;background:#F4EDDF;border-radius:10px;font-size:13px;color:#5E5448;line-height:1.6"><i class="ti ti-lock"></i> 目前為查看模式：可查看、搜尋與輸出座位，無法安排或移動賓客。</div>
<?php endif; ?>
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

  <!-- G18：座位安排統計（人數只算已確認出席；未安排＝預計出席－已安排） -->
  <div class="stats-row seat-stats" aria-label="桌數與賓客人數統計">
    <div class="stat-card"><div class="stat-label">總桌數</div><div class="stat-value" id="st-tables">—</div><div class="stat-sub">桌</div></div>
    <div class="stat-card" title="主桌含新人固定席；一般桌已有賓客安排即計入"><div class="stat-label">已安排桌數</div><div class="stat-value" id="st-seated-tables" style="color:#3B6D11">—</div><div class="stat-sub">桌</div></div>
    <div class="stat-card"><div class="stat-label">尚未安排桌數</div><div class="stat-value" id="st-unseated-tables" style="color:#854F0B">—</div><div class="stat-sub">桌</div></div>
    <div class="stat-card" title="只計已確認出席賓客，不含新人固定席"><div class="stat-label">總賓客人數</div><div class="stat-value" id="st-expected">—</div><div class="stat-sub">人</div></div>
    <div class="stat-card"><div class="stat-label">已安排人數</div><div class="stat-value" id="st-seated" style="color:#3B6D11">—</div><div class="stat-sub">人</div></div>
    <div class="stat-card"><div class="stat-label">尚未安排人數</div><div class="stat-value" id="st-unseated" style="color:#854F0B">—</div><div class="stat-sub">人</div></div>
  </div>
  <style>.seat-stats{grid-template-columns:repeat(3,minmax(0,1fr))}@media(max-width:768px){.seat-stats{grid-template-columns:repeat(3,minmax(0,1fr));gap:8px}.seat-stats .stat-card{padding:12px 8px;min-width:0}}</style>

  <link rel="stylesheet" href="/wedding/assets/css/seating-floorplan.css?v=g34">
  <div id="seating-floorplan" aria-label="現場桌次圖"></div>
  <div id="seating-list-view" hidden>
    <div id="head-table-slot"></div>
    <div id="table-list" class="table-list"></div>
  </div>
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

<!-- G35：輸出場地圖選項 -->
<div class="modal-overlay" id="modal-map-export">
  <div class="modal" style="width:460px">
    <h3>輸出場地圖</h3>
    <p style="font-size:12.5px;color:#74695C;margin:-8px 0 12px">選擇這份 PDF 要顯示的內容</p>
    <div class="mx-presets" role="group" aria-label="快速選項">
      <button type="button" class="mx-preset" data-preset="hotel" onclick="mapExportPreset('hotel')">給飯店（不含賓客）</button>
      <button type="button" class="mx-preset" data-preset="full" onclick="mapExportPreset('full')">完整版（含賓客名單）</button>
    </div>
    <label class="mx-opt"><input type="checkbox" checked disabled><span>飯店桌號與場地配置<small>固定顯示</small></span></label>
    <label class="mx-opt"><input type="checkbox" id="mx-name" onchange="mapExportSync()"><span>桌名<small>系統內的桌位名稱，例如「男方-新郎-朋友1桌」</small></span></label>
    <label class="mx-opt"><input type="checkbox" id="mx-count" onchange="mapExportSync()"><span>人數（已安排／容量）</span></label>
    <label class="mx-opt"><input type="checkbox" id="mx-veg" onchange="mapExportSync()"><span>素食人數</span></label>
    <label class="mx-opt"><input type="checkbox" id="mx-baby" onchange="mapExportSync()"><span>嬰兒座椅數</span></label>
    <label class="mx-opt"><input type="checkbox" id="mx-guests" onchange="mapExportSync()"><span>賓客名單<small>不勾選時，PDF 內不會出現任何賓客姓名</small></span></label>
    <div class="modal-footer">
      <button class="btn" type="button" onclick="closeModal('modal-map-export')">取消</button>
      <button class="btn btn-primary" type="button" onclick="doMapExport()">輸出</button>
    </div>
  </div>
</div>
<style>
.mx-presets{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px}
.mx-preset{border:1px solid #D9C6A5;border-radius:999px;background:#fff;color:#5E5448;padding:6px 14px;font:inherit;font-size:13px;cursor:pointer}
.mx-preset.on{background:#957341;border-color:#957341;color:#fff}
.mx-opt{display:flex;align-items:flex-start;gap:10px;padding:10px 0;border-top:.5px solid #EFE6D6;font-size:14px;cursor:pointer}
.mx-opt input{width:18px;height:18px;margin:1px 0 0;accent-color:#957341;flex-shrink:0}
.mx-opt small{display:block;font-size:12px;color:#8A7D6A;margin-top:2px}
</style>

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

<!-- 指派賓客 Modal（N4 2026-10-20：關係篩選＋已選名單，一次加入多組） -->
<style>
.as2-modal{width:920px;max-width:95vw;max-height:92vh;display:flex;flex-direction:column}
.as2-body{display:flex;gap:20px;min-height:0;flex:1}
.as2-left{flex:1;min-width:0;display:flex;flex-direction:column;gap:10px}
.as2-row{display:flex;gap:8px}
.as2-row select{flex:1;min-width:0}
.as2-left select,.as2-left input[type=text]{padding:8px 10px;border:.5px solid #D9C6A5;border-radius:8px;font-size:13px;font-family:inherit;color:#3D362E;background:#fff;outline:none}
.as2-left select:disabled{background:#FAF6EE;color:#74695C}
.as2-tools{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;font-size:12px;color:#5E544A}
.as2-tools label{display:flex;align-items:center;gap:6px;cursor:pointer}
.as2-tools input{width:16px;height:16px;margin:0;accent-color:#9C7F52}
.as2-list{border:.5px solid #E6DCC8;border-radius:10px;overflow-y:auto;min-height:120px;max-height:46vh}
.as2-item{display:flex;align-items:center;gap:10px;padding:10px 14px;border-bottom:.5px solid #E6DCC8;cursor:pointer}
.as2-item:last-child{border-bottom:none}
.as2-item.on{background:#FFFBF3}
.as2-item.off{cursor:not-allowed;color:#74695C}
.as2-item input{width:18px;height:18px;margin:0;accent-color:#9C7F52;flex:none}
.as2-name{flex:1;min-width:0;display:flex;flex-direction:column;gap:2px}
.as2-name b{font-weight:500}
.as2-sub{font-size:11px;color:#74695C}
.as2-empty{padding:16px;color:#74695C;font-size:13px;text-align:center}
.as2-more{align-self:center}
.as2-cart{width:320px;flex:none;display:flex;flex-direction:column;gap:10px;background:#FAF6EE;border:.5px solid #E6DCC8;border-radius:10px;padding:14px;min-height:0}
.as2-cart-head{display:flex;justify-content:space-between;align-items:center}
.as2-cart-list{flex:1;min-height:60px;overflow-y:auto;display:flex;flex-direction:column;gap:6px}
.as2-ci{display:flex;align-items:center;gap:8px;padding:9px 10px;background:#fff;border-radius:8px;border:.5px solid #E6DCC8}
.as2-ci.bad{border-color:#E3AB8E;background:#FFF6F2}
.as2-ci .why{font-size:11px;color:#B23A22}
.as2-cap{padding:10px 12px;background:#F3E9D4;border-radius:8px;display:flex;flex-direction:column;gap:4px;font-size:13px}
.as2-cap.over{background:#FBEAE3}
.as2-cap .l2{display:flex;justify-content:space-between;font-size:12px;color:#5E544A;gap:8px}
.as2-cap .err{font-size:12px;color:#B23A22}
.as2-back,.as2-mbar{display:none}
.as2-tip{display:flex;align-items:flex-start;gap:6px;font-size:13px;color:#776c5b;line-height:1.5}
.as2-tip-m{display:none}
.as2-cap details{font-size:12px;color:#776c5b}
.as2-cap summary{cursor:pointer;display:inline-flex;align-items:center;gap:4px}
.as2-cap details p{margin:4px 0 0;line-height:1.5}
@media (max-width:720px){
  .as2-body{display:block;overflow-y:auto}
  .as2-cart{display:none;width:auto}
  .as2-modal.show-cart .as2-left{display:none}
  .as2-modal.show-cart .as2-cart{display:flex}
  .as2-modal.show-cart .as2-mbar{display:none}
  .as2-back{display:inline-flex}
  .as2-tip-d{display:none}
  .as2-tip-m{display:inline}
  .as2-mbar{display:flex;align-items:center;gap:8px;padding:10px 12px;margin-top:10px;background:#FAF6EE;border:.5px solid #E6DCC8;border-radius:10px}
  .as2-list{max-height:none}
}
</style>
<div class="modal-overlay" id="modal-assign">
  <div class="modal as2-modal" id="as2-modal">
    <h3 id="assign-title">指派賓客到此桌</h3>
    <div class="as2-body">
      <div class="as2-left">
        <div class="as2-row">
          <select id="as2-top" aria-label="跟誰有關" onchange="as2TopChanged()"></select>
          <select id="as2-sub" aria-label="關係類別" onchange="as2Reload()"></select>
        </div>
        <input type="text" id="as2-q" aria-label="搜尋姓名" placeholder="或輸入姓名（跨所有關係）" oninput="as2QueryInput()">
        <div class="as2-tip"><i class="ti ti-info-circle" aria-hidden="true"></i><span class="as2-tip-d">勾選加入右側名單，切換篩選仍會保留。</span><span class="as2-tip-m">勾選加入已選名單，切換篩選仍會保留。</span></div>
        <div class="as2-tools">
          <label><input type="checkbox" id="as2-all" onchange="as2ToggleAll(this.checked)">全選</label>
          <span id="as2-count"></span>
          <label><input type="checkbox" id="as2-pending" onchange="as2Reload()">也顯示待確認</label>
        </div>
        <div class="as2-list" id="as2-list"></div>
        <button type="button" class="btn btn-sm as2-more" id="as2-more" style="display:none" onclick="as2LoadMore()"></button>
      </div>
      <div class="as2-cart">
        <button type="button" class="btn btn-sm as2-back" onclick="as2ShowCart(false)">‹ 繼續選擇</button>
        <div class="as2-cart-head"><strong style="font-weight:600;font-size:14px">已選名單</strong><span id="as2-cart-count" style="font-size:12px;color:#5E544A"></span></div>
        <div class="as2-cart-list" id="as2-cart-list"></div>
        <div class="as2-cap" id="as2-cap"></div>
        <button type="button" class="btn btn-primary" id="as2-confirm" style="justify-content:center;min-height:40px" onclick="as2Confirm()">確認加入此桌</button>
      </div>
    </div>
    <div class="as2-mbar" id="as2-mbar">
      <div style="flex:1;display:flex;flex-direction:column;gap:2px"><span id="as2-mbar-main" style="font-weight:500"></span><span id="as2-mbar-sub" style="font-size:12px;color:#5E544A"></span></div>
      <button type="button" class="btn btn-primary" onclick="as2ShowCart(true)">查看已選</button>
    </div>
    <div class="modal-footer"><button class="btn" onclick="as2Close()">關閉</button></div>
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

<!-- 指定主桌賓客：N5（2026-10-21）改用與一般桌相同的指派視窗（modal-assign，as2Mode=head） -->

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
const CAN_SEAT_EDIT = <?= json_encode($canSeatEdit) ?>; // G37：座位安排＋編輯權限才可移入／移出賓客，伺服器端同樣檢查
const PENDING_GUEST_ID   = <?= json_encode($assignGuestId) ?>;
const PENDING_GUEST_FROM = <?= json_encode($assignGuestFrom) ?>;
const VAPID_PUBLIC_KEY = <?= json_encode(wp_push_public_key()) ?>;

let activeTableId   = null;
let activeTableName = '';
let activeCapacity  = 0;
let activeFilled    = 0;
let activeBabySeats = 0;

// 嬰兒座椅佔位調整（G5，需與 includes/auth.php 的 babySeatPenalty 保持一致）：
// 回覆人數已含寶寶；整桌有嬰兒座椅時第一張放專用位，整桌少算 1 位；第二張起佔寶寶本人的位置，不另加。
function babySeatPenalty(babySeats) {
  return babySeats > 0 ? -1 : 0;
}
// G5 防呆：勾了嬰兒座椅，但張數 ≥ 回覆人數（寶寶需要大人陪同，人數一定填錯）
function babyCountSuspect(g) {
  if (g.baby_seat != '1') return false;
  return (parseInt(g.baby_seat_count) || 1) >= (parseInt(g.headcount) || 0);
}
const BABY_SUSPECT_TAG = '<span class="badge badge-red" style="margin-left:6px" title="勾了嬰兒座椅，但人數不足以包含陪同的大人，請到賓客管理確認">人數待確認</span>';
let pendingGuest       = null;
let pendingGuestSource = null; // 'checkin'：從報到頁面待分配按鈕進來／'queue'：從待分配座位頁面點指派座位進來

let expandedTables   = new Set();
let tableGuestsCache = {};
// G26：展開桌次先顯示已讀過／背景預載的名單，再向伺服器更新；以請求序號避免舊回應蓋掉新資料
let guestReqSeq = 0;
let tableGuestsStamp = {};
let headGuestsCache = null;
function applyTableGuests(id, rows, stamp) {
  if ((tableGuestsStamp[id] || 0) > stamp) return false;
  tableGuestsStamp[id] = stamp;
  tableGuestsCache[id] = rows;
  const body = document.getElementById(`table-body-${id}`);
  if (body) body.innerHTML = renderSeatedListHtml(id, rows);
  return true;
}
let preloadSeq = 0;
async function preloadAllTableGuests(tables) {
  const seq = ++preloadSeq, stamp = ++guestReqSeq;
  try {
    const r = await (await fetch('/wedding/api/seats.php?all_table_guests=1')).json();
    if (!r.ok || seq !== preloadSeq) return;
    const byTable = r.data || {};
    tables.forEach(function(t){
      if (parseInt(t.is_head_table) === 1) return;
      applyTableGuests(t.id, byTable[t.id] || [], stamp);
    });
  } catch (e) { /* 預載失敗不影響操作，展開時仍會個別讀取 */ }
}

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
  loadSeatStats();
  const res  = await fetch('/wedding/api/seats.php');
  const data = await res.json();
  if (!data.ok) return;
  renderTableList(data.data);
  preloadAllTableGuests(data.data);
}

// G18：統計卡跟著桌位列表一起更新（安排、移除、指定主桌、新增／刪除桌位後都會重新載入）
let seatStatsSeq = 0;
async function loadSeatStats() {
  const seq = ++seatStatsSeq;
  try {
    const res = await fetch('/wedding/api/seats.php?summary=1');
    const d = await res.json();
    if (seq !== seatStatsSeq || !d.ok) return;
    document.getElementById('st-tables').textContent = d.data.tables;
    document.getElementById('st-seated-tables').textContent = d.data.seated_tables;
    document.getElementById('st-unseated-tables').textContent = d.data.unseated_tables;
    document.getElementById('st-expected').textContent = d.data.expected;
    document.getElementById('st-seated').textContent = d.data.seated;
    document.getElementById('st-unseated').textContent = d.data.unseated;
  } catch (e) {}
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
      const effFilled = Math.max(0, filled + babySeatPenalty(babySeats));
      const pct       = capacity > 0 ? Math.min(100, Math.round(effFilled / capacity * 100)) : 0;
      const full      = effFilled >= capacity;
      const isOpen    = expandedTables.has(t.id);
      const babyMeta  = babySeats > 0 ? `（嬰兒座椅 ${babySeats} 張，專用位已使用）` : '';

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
      } else if (!CAN_SEAT_EDIT) {
        controlHtml = '';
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
  window.dispatchEvent(new CustomEvent('seats:updated', {detail:tables}));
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
    if (!CAN_SEAT_EDIT) return `<div class="seated-item">
      <span style="flex:1">${esc(g.name)}（${seatableOf(g)} 人）${babyTag}${babyCountSuspect(g) ? BABY_SUSPECT_TAG : ''}${headBadge}</span>
    </div>`;
    return `<div class="seated-item">
      <input type="checkbox" class="bulk-chk" ${checked ? 'checked' : ''} onchange="toggleSeatedSelect(${tableId}, ${g.id}, this)">
      <span style="flex:1">${esc(g.name)}（${seatableOf(g)} 人）${babyTag}${babyCountSuspect(g) ? BABY_SUSPECT_TAG : ''}${headBadge}</span>
      <button onclick="unassign(${g.id})">移出</button>
    </div>`;
  }).join('');
  if (!CAN_SEAT_EDIT) return rows;
  return rows + `<div class="inline-bulk" id="seated-bulk-${tableId}" style="display:${sel.size > 0 ? 'flex' : 'none'}">
    <span>已選取 <b id="seated-bulk-count-${tableId}">${sel.size}</b> 位</span>
    <button onclick="bulkUnassignSeated(${tableId})">移出已選取</button>
  </div>`;
}

// ---- 主桌展開列表 ----

async function loadHeadTableGuests(id) {
  const first = document.getElementById(`table-body-${id}`);
  if (first) first.innerHTML = headGuestsCache ? renderHeadTableBodyHtml(id, headGuestsCache) : SEATS_LOADING_HTML;
  let data;
  try { data = await (await fetch('/wedding/api/seats.php?head_table_guests=1')).json(); }
  catch (e) { if (!headGuestsCache && first) first.innerHTML = SEATS_LOAD_FAIL_HTML; return; }
  if (!data.ok) return;
  headGuestsCache = data.data;
  const body = document.getElementById(`table-body-${id}`);
  if (body) body.innerHTML = renderHeadTableBodyHtml(id, data.data);
}

function renderHeadTableBodyHtml(tableId, guests) {
  const rows = guests.map(function(g){
    return `<div class="seated-item">
      <span style="flex:1">${esc(g.name)}<span class="head-count-chip"><i class="ti ti-crown"></i> 主桌 ${g.head_table_count} 人</span></span>
      ${IS_ADMIN ? `<span>
        <i class="ti ti-pencil head-mini-icon" title="調整人數" onclick="openHeadTableEdit(${g.id}, '${esc(g.name)}', ${g.head_table_count}, ${g.headcount})"></i>
        <i class="ti ti-x head-mini-icon danger" title="移出主桌" onclick="removeHeadTableGuest(${g.id})"></i>
      </span>` : ''}
    </div>`;
  }).join('');
  return `<div class="pinned-row"><i class="ti ti-crown crown-icon"></i> 新郎<span class="pinned-fixed">固定座位</span></div>`
    + `<div class="pinned-row"><i class="ti ti-crown crown-icon"></i> 新娘<span class="pinned-fixed">固定座位</span></div>`
    + rows
    + (IS_ADMIN ? `<div style="padding:10px 14px"><button class="btn btn-sm btn-primary" onclick="openHeadTableSearch(${tableId})"><i class="ti ti-user-plus"></i> 指定主桌賓客</button></div>` : '');   // 只有最高權限可指定（N5，後端同樣限制）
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

const SEATS_LOADING_HTML   = '<div style="padding:12px 14px;font-size:12px;color:#8A7D6A">讀取中…</div>';
const SEATS_LOAD_FAIL_HTML = '<div style="padding:12px 14px;font-size:12px;color:#B23A22">名單讀取失敗，請收合後再展開一次</div>';
async function loadTableGuests(id) {
  const stamp = ++guestReqSeq;
  const first = document.getElementById(`table-body-${id}`);
  if (first) first.innerHTML = tableGuestsCache[id] ? renderSeatedListHtml(id, tableGuestsCache[id]) : SEATS_LOADING_HTML;
  let data;
  try { data = await (await fetch(`/wedding/api/seats.php?table_id=${id}`)).json(); }
  catch (e) { if (!tableGuestsCache[id] && first) first.innerHTML = SEATS_LOAD_FAIL_HTML; return; }
  if (!data.ok) return;
  applyTableGuests(id, data.data, stamp);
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
  as2Mode = 'table';
  document.getElementById('assign-title').textContent = '指派賓客到 ' + name;
  as2Open();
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

// ---- N4 指派視窗：關係篩選＋已選名單（一次加入多組）----
// 容量規則與後端相同：佔位＝人數−主桌人數；整桌有嬰兒座椅時第一張放專用位、整桌少算 1 位，第二張起已含在人數內（G5）。
// 後端 bulk_assign 會在交易中重新計算，畫面只是預覽；整批成功才寫入。
let as2Tree = null;           // 關係分類樹（第一次開視窗時載入）
let as2Rows = [];             // 目前列表顯示的候選賓客
let as2Total = 0;
let as2Cart = new Map();      // 已選名單：id → 賓客資料
let as2Bad = new Map();       // 送出失敗時有問題的賓客：id → 原因
let as2Seq = 0;               // 忽略過期的查詢回應
let as2QTimer = null;
let as2Mode = 'table';        // 'table'＝一般桌、'head'＝指定主桌（N5）
let as2HeadCount = new Map(); // 主桌模式：id → 坐主桌人數（預設 1）

function as2Baby(g){ return g.baby_seat == '1' ? (parseInt(g.baby_seat_count) || 0) : 0; }
function as2RemainNow(){
  if (as2Mode === 'head') return activeCapacity - activeFilled;   // 主桌的 filled 已含新郎新娘 2 位與所有主桌人數
  return activeCapacity - activeFilled - babySeatPenalty(activeBabySeats);
}
// 加入一批賓客後「額外」需要的座位（人數＋嬰兒座椅調整的差額；桌上原有的調整已算在目前剩餘裡，不重複算）
function as2Required(people, baby){
  if (as2Mode === 'head') return people;   // 主桌不套用嬰兒座椅佔位規則（原設計）
  return people + babySeatPenalty(activeBabySeats + baby) - babySeatPenalty(activeBabySeats);
}
function as2Fits(g){
  if (as2Mode === 'head') return as2RemainNow() >= 1;   // 至少能坐 1 人才可選
  return as2Required(seatableOf(g), as2Baby(g)) <= as2RemainNow();
}
function as2People(g){ return as2Mode === 'head' ? (as2HeadCount.get(Number(g.id)) || 1) : seatableOf(g); }

async function as2Open(){
  as2Cart = new Map(); as2Bad = new Map(); as2HeadCount = new Map(); as2Rows = []; as2Total = 0;
  document.getElementById('as2-modal').classList.remove('show-cart');
  document.getElementById('as2-q').value = '';
  document.getElementById('as2-pending').checked = false;
  openModal('modal-assign');
  if (!as2Tree) {
    try {
      const r = await (await fetch('/wedding/api/seats.php?whos_tree=1')).json();
      as2Tree = r.ok ? r.data : [];
    } catch (e) { as2Tree = []; }
  }
  const top = document.getElementById('as2-top');
  top.innerHTML = '<option value="">所有關係</option>' +
    as2Tree.map(t => `<option value="${t.id}">${esc(t.label)}</option>`).join('') +
    '<option value="none">未分類</option>';
  document.getElementById('as2-top').disabled = false;
  document.getElementById('as2-sub').dataset.top = '';
  as2FillSub();
  as2Reload();
  as2RenderCart();
}

function as2FillSub(){
  const topVal = document.getElementById('as2-top').value;
  const sub = document.getElementById('as2-sub');
  const t = (as2Tree || []).find(x => String(x.id) === topVal);
  const keep = sub.dataset.top === topVal ? sub.value : '';   // 同一個第一層時保留原本選的關係類別
  sub.innerHTML = '<option value="">全部類別</option>' + (t ? t.children.map(c => `<option value="${c.id}">${esc(c.label)}</option>`).join('') : '');
  sub.dataset.top = topVal;
  if (keep && t && t.children.some(c => String(c.id) === keep)) sub.value = keep;
  sub.disabled = !t || document.getElementById('as2-q').value.trim() !== '';
}
function as2TopChanged(){ as2FillSub(); as2Reload(); }
function as2QueryInput(){
  const hasQ = document.getElementById('as2-q').value.trim() !== '';
  document.getElementById('as2-top').disabled = hasQ;
  as2FillSub();
  clearTimeout(as2QTimer);
  as2QTimer = setTimeout(as2Reload, 250);
}

function as2Url(offset){
  const p = new URLSearchParams({ candidates: '1', offset: String(offset) });
  const q = document.getElementById('as2-q').value.trim();
  if (q) p.set('q', q);
  else {
    p.set('rel_top', document.getElementById('as2-top').value);
    p.set('rel_sub', document.getElementById('as2-sub').value);
  }
  if (document.getElementById('as2-pending').checked) p.set('include_pending', '1');
  if (as2Mode === 'head') p.set('mode', 'head');
  return '/wedding/api/seats.php?' + p.toString();
}

async function as2Reload(){ as2Rows = []; as2Total = 0; await as2Fetch(0); }
async function as2LoadMore(){ await as2Fetch(as2Rows.length); }
async function as2Fetch(offset){
  const seq = ++as2Seq;
  const q = document.getElementById('as2-q').value.trim();
  let r;
  try { r = await (await fetch(as2Url(offset))).json(); } catch (e) { r = { ok: false }; }
  if (seq !== as2Seq) return;
  if (!r.ok) { as2RenderList(r.error || '讀取失敗，請稍後再試'); return; }
  as2Total = r.data.total;
  as2Rows = offset === 0 ? r.data.rows : as2Rows.concat(r.data.rows);
  as2RenderList(as2Rows.length ? '' : '沒有符合條件、尚未安排的賓客');
}

function as2StatusBadge(g){
  return g.rsvp_status === 'pending'
    ? '<span class="badge badge-amber">待確認</span>'
    : '<span class="badge badge-green">已確認</span>';
}

function as2RenderList(emptyMsg){
  const list = document.getElementById('as2-list');
  if (!as2Rows.length) {
    list.innerHTML = `<div class="as2-empty">${esc(emptyMsg || '')}</div>`;
  } else {
    list.innerHTML = as2Rows.map(g => {
      const inCart = as2Cart.has(Number(g.id));
      const fits = as2Fits(g);
      const baby = as2Baby(g);
      const cls = !fits ? 'off' : (inCart ? 'on' : '');
      return `<label class="as2-item ${cls}">
        <input type="checkbox" ${inCart ? 'checked' : ''} ${fits ? '' : 'disabled'} onchange="as2Toggle(${Number(g.id)}, this.checked)">
        <span class="as2-name"><b>${esc(g.name)}</b><span class="as2-sub">${g.rsvp_name ? '表單填：' + esc(g.rsvp_name) + '・' : ''}${esc(g.relation || '未分類')}${as2Mode === 'head' ? '・' + (g.table_name ? '已在' + esc(g.table_name) : '尚未安排座位') : ''}</span></span>
        ${!fits ? '<span style="font-size:11px;color:#B23A22">位置不足</span>' : ''}
        ${baby && as2Mode !== 'head' ? `<span class="badge badge-amber">嬰兒椅 ${baby}</span>` : ''}
        ${babyCountSuspect(g) ? '<span class="badge badge-red" title="勾了嬰兒座椅，但人數不足以包含陪同的大人，請到賓客管理確認">人數待確認</span>' : ''}
        <span class="badge badge-purple">${as2Mode === 'head' ? (parseInt(g.headcount) || 0) : seatableOf(g)} 人</span>
        ${as2StatusBadge(g)}
      </label>`;
    }).join('');
  }
  document.getElementById('as2-count').textContent = as2Total ? `尚未安排桌次・共 ${as2Total} 組` + (as2Rows.length < as2Total ? `，顯示 ${as2Rows.length} 組` : '') : '';
  const more = document.getElementById('as2-more');
  if (as2Rows.length < as2Total) { more.style.display = ''; more.textContent = `載入更多（還有 ${as2Total - as2Rows.length} 組）`; }
  else more.style.display = 'none';
  as2SyncAll();
}

// 全選：目前列表中「可選」的賓客全部在已選名單內才打勾；只勾部分時維持空白
function as2SyncAll(){
  const selectable = as2Rows.filter(as2Fits);
  const all = document.getElementById('as2-all');
  all.disabled = selectable.length === 0;
  all.checked = selectable.length > 0 && selectable.every(g => as2Cart.has(Number(g.id)));
}
function as2ToggleAll(on){
  as2Rows.filter(as2Fits).forEach(g => {
    const id = Number(g.id);
    if (on) { if (!as2Cart.has(id)) { as2Cart.set(id, g); as2HeadCount.set(id, 1); } }
    else { as2Cart.delete(id); as2HeadCount.delete(id); }
  });
  as2RenderList(); as2RenderCart();
}
function as2Toggle(id, on){
  const g = as2Rows.find(x => Number(x.id) === id);
  if (on && g) { as2Cart.set(id, g); as2HeadCount.set(id, 1); } else { as2Cart.delete(id); as2HeadCount.delete(id); }
  as2Bad.delete(id);
  as2RenderList(); as2RenderCart();
}
function as2Remove(id){ as2Cart.delete(id); as2HeadCount.delete(id); as2Bad.delete(id); as2RenderList(); as2RenderCart(); }
// 主桌模式：調整這筆坐主桌的人數（1～該筆人數）
function as2SetCount(id, v){
  const g = as2Cart.get(id); if (!g) return;
  const max = parseInt(g.headcount) || 1;
  let n = parseInt(v) || 1; n = Math.max(1, Math.min(max, n));
  as2HeadCount.set(id, n); as2Bad.delete(id); as2RenderCart();
}

function as2CartTotals(){
  let people = 0, baby = 0;
  as2Cart.forEach(g => { people += as2People(g); if (as2Mode !== 'head') baby += as2Baby(g); });
  return { groups: as2Cart.size, people, baby, required: as2Required(people, baby), remain: as2RemainNow() };
}

function as2RenderCart(){
  const t = as2CartTotals();
  document.getElementById('as2-cart-count').textContent = t.groups ? `${t.groups} 組，共 ${t.people} 人` : '尚未選擇';
  const list = document.getElementById('as2-cart-list');
  list.innerHTML = t.groups ? Array.from(as2Cart.values()).map(g => {
    const id = Number(g.id);
    const why = as2Bad.get(id);
    const baby = as2Baby(g);
    return `<div class="as2-ci ${why ? 'bad' : ''}">
      <div class="as2-name"><b>${esc(g.name)}</b><span class="as2-sub">${esc(g.relation || '未分類')}${as2Mode === 'head'
        ? `・共 ${parseInt(g.headcount) || 0} 人${g.table_name ? '・已在' + esc(g.table_name) : ''}`
        : `・${seatableOf(g)} 人${baby ? `・嬰兒椅 ${baby}` : ''}`}</span>${why ? `<span class="why">${esc(why)}</span>` : ''}</div>
      ${as2Mode === 'head' ? `<label style="display:flex;align-items:center;gap:4px;font-size:12px;color:#5E544A;white-space:nowrap">坐主桌<input type="number" min="1" max="${parseInt(g.headcount) || 1}" value="${as2HeadCount.get(id) || 1}" style="width:52px;padding:4px 6px;border:.5px solid #D9C6A5;border-radius:6px;font-size:13px;font-family:inherit" onchange="as2SetCount(${id}, this.value)">人</label>` : ''}
      <button type="button" class="btn btn-sm btn-danger" onclick="as2Remove(${id})">移出</button>
    </div>`;
  }).join('') : '<div class="as2-empty">在左邊勾選要加入這一桌的賓客</div>';

  const over = t.required > t.remain;
  const totalBaby = activeBabySeats + t.baby;
  // G5：說明這次的嬰兒座椅用不用到專用位（數字已含在「需 N 位」）
  const babyWhere = activeBabySeats > 0
    ? `專用位已被使用，${t.baby > 1 ? '每張' : '這張'}佔 1 個一般座位`
    : (t.baby > 1 ? '第一張放專用位，其餘每張佔 1 個一般座位' : '放專用位，不佔一般座位');
  const babyLine = (as2Mode !== 'head' && t.baby)
    ? `<div class="l2"><span>已選嬰兒座椅 ${t.baby} 張（${babyWhere}）</span></div>` : '';
  const cap = document.getElementById('as2-cap');
  cap.className = 'as2-cap' + (over ? ' over' : '');
  cap.innerHTML =
    `<div class="l2" style="font-size:13px;color:#3D362E"><span>目前剩 <strong>${t.remain}</strong> 位</span><span>需 <strong>${t.required}</strong> 位</span></div>` +
    babyLine +
    (as2Mode === 'head' ? '' : `<details><summary><i class="ti ti-help-circle" aria-hidden="true"></i>嬰兒椅佔位規則</summary><p>回覆人數已含寶寶。每桌除了一般座位，另有 1 個嬰兒座椅專用位：第一張嬰兒座椅放專用位，不佔一般座位；第二張起每張佔 1 個一般座位。</p></details>`) +
    (over ? `<div class="err">超過 ${t.required - t.remain} 位，請從已選名單移出部分賓客</div>`
          : (t.groups ? `<div class="l2"><span></span><span>加入後剩 <strong style="color:#3D362E">${t.remain - t.required}</strong> 位</span></div>` : ''));
  const btn = document.getElementById('as2-confirm');
  btn.disabled = !t.groups || over;
  const verb = as2Mode === 'head' ? '確認指定到主桌' : '確認加入此桌';
  btn.textContent = t.groups ? `${verb}（${t.groups} 組，${t.people} 人）` : verb;
  document.getElementById('as2-mbar-main').textContent = t.groups ? `已選 ${t.groups} 組，共 ${t.people} 人` : '尚未選擇';
  document.getElementById('as2-mbar-sub').textContent = over ? `超過 ${t.required - t.remain} 位` : `目前剩 ${t.remain} 位｜加入後剩 ${t.remain - t.required} 位`;
}

function as2ShowCart(on){ document.getElementById('as2-modal').classList.toggle('show-cart', !!on); }

function as2Close(){
  if (as2Cart.size && !confirm(`放棄已選的 ${as2Cart.size} 組？`)) return;
  as2Cart = new Map(); as2Bad = new Map();
  closeModal('modal-assign');
}

async function as2Refresh(){
  if (as2Mode === 'head') {
    await loadSeats();
    const t = lastTablesData.find(x => x.id === activeTableId);
    if (t) { activeCapacity = parseInt(t.capacity) || 0; activeFilled = parseInt(t.filled) || 0; }
    loadNeedSeatList();
    if (headTableTargetId) loadHeadTableGuests(headTableTargetId);
    return;
  }
  const gStamp = ++guestReqSeq;
  const gRes  = await fetch(`/wedding/api/seats.php?table_id=${activeTableId}`);
  const gData = await gRes.json();
  if (gData.ok) {
    activeFilled = gData.data.reduce((s,g) => s + seatableOf(g), 0);
    activeBabySeats = gData.data.reduce((s,g) => s + as2Baby(g), 0);
    applyTableGuests(activeTableId, gData.data, gStamp);
  }
  loadSeats();
  loadNeedSeatList();
}

async function as2Confirm(){
  const t = as2CartTotals();
  if (!t.groups || t.required > t.remain) return;
  const btn = document.getElementById('as2-confirm');
  btn.disabled = true;
  let r;
  try {
    const res = await fetch('/wedding/api/seats.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
      body: JSON.stringify(as2Mode === 'head'
        ? { csrf: CSRF, action: 'bulk_head_assign', items: Array.from(as2Cart.keys()).map(id => ({ guest_id: id, count: as2HeadCount.get(id) || 1 })) }
        : { csrf: CSRF, action: 'bulk_assign', table_id: activeTableId, guest_ids: Array.from(as2Cart.keys()) })
    });
    r = await res.json();
  } catch (e) { r = { ok: false, error: '連線失敗，請稍後再試' }; }
  if (r.ok) {
    const n = as2Cart.size;
    as2Cart = new Map(); as2Bad = new Map(); as2HeadCount = new Map();
    closeModal('modal-assign');
    await as2Refresh();
    alert(as2Mode === 'head' ? `已指定 ${n} 組賓客到主桌` : `已將 ${n} 組賓客加入 ${activeTableName}`);
    return;
  }
  // 失敗：保留已選名單，標示有問題的賓客；整批都沒有寫入
  as2Bad = new Map();
  if (r.data && Array.isArray(r.data.problems)) r.data.problems.forEach(p => as2Bad.set(Number(p.id), p.reason));
  if (r.data && typeof r.data.remaining === 'number') {
    // 座位數已被別人改變：用伺服器的最新資料重新計算
    await as2Refresh();
  }
  as2RenderCart();
  as2Reload();
  alert((r.error || '加入失敗') + '（這次沒有加入任何賓客）');
}

let renamingTableId = null;
let headTableTargetId   = null; // 目前在哪一桌展開「指定主桌賓客」搜尋視窗
let headTableEditGuestId = null; // 目前在調整哪位賓客的主桌人數

// ---- G35：輸出場地圖選項（記住上次勾選）----
const MX_KEYS = ['name','count','veg','baby','guests'];
const MX_PRESETS = { hotel: {name:1,count:1,veg:1,baby:1,guests:0}, full: {name:1,count:1,veg:0,baby:1,guests:1} };
function mapExportSet(v) { MX_KEYS.forEach(k => { document.getElementById('mx-' + k).checked = !!v[k]; }); mapExportSync(); }
function mapExportGet() { const v = {}; MX_KEYS.forEach(k => { v[k] = document.getElementById('mx-' + k).checked ? 1 : 0; }); return v; }
function mapExportSync() {
  const v = mapExportGet();
  document.querySelectorAll('.mx-preset').forEach(b => {
    const p = MX_PRESETS[b.dataset.preset];
    b.classList.toggle('on', MX_KEYS.every(k => !!p[k] === !!v[k]));
  });
}
function mapExportPreset(name) { mapExportSet(MX_PRESETS[name]); }
function openMapExport() {
  let saved = null;
  try { saved = JSON.parse(localStorage.getItem('wedding.mapExport') || 'null'); } catch (e) { saved = null; }
  mapExportSet(saved && typeof saved === 'object' ? saved : MX_PRESETS.hotel);
  openModal('modal-map-export');
}
function doMapExport() {
  const v = mapExportGet();
  try { localStorage.setItem('wedding.mapExport', JSON.stringify(v)); } catch (e) {}
  const q = MX_KEYS.map(k => k + '=' + v[k]).join('&');
  // G35R1：以 noopener 開啟，列印頁在獨立分頁執行；否則列印視窗開啟期間會卡住座位安排頁（喜餅總表已採此方式）
  window.open('/wedding/pages/seats_print_map.php?' + q, '_blank', 'noopener');
  closeModal('modal-map-export');
}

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
  // N5（2026-10-21）：改用與一般桌相同的多選視窗；主桌容量＝新郎新娘 2 位＋所有主桌人數（不計嬰兒椅）
  headTableTargetId = tableId;
  const t = lastTablesData.find(x => x.id === tableId) || {};
  as2Mode = 'head';
  activeTableId   = tableId;
  activeTableName = t.name || '主桌';
  activeCapacity  = parseInt(t.capacity) || 0;
  activeFilled    = parseInt(t.filled) || 0;
  activeBabySeats = 0;
  document.getElementById('assign-title').textContent = '指定主桌賓客（' + activeTableName + '）';
  as2Open();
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

// G26R2：多選按鈕移到場地圖工具列（只在桌次清單顯示），啟用中顯示「取消多選」
function syncTableSelectButton() {
  const btn = document.getElementById('table-select-toggle-btn');
  if (!btn) return;
  btn.classList.toggle('active', tableSelectMode);
  btn.textContent = tableSelectMode ? '取消多選' : '多選';
  btn.setAttribute('aria-pressed', String(tableSelectMode));
}

function toggleTableSelectMode() {
  tableSelectMode = !tableSelectMode;
  selectedTableIds.clear();
  syncTableSelectButton();
  updateTableBulkBar();
  loadSeats();
}

function exitTableSelectMode() {
  tableSelectMode = false;
  selectedTableIds.clear();
  syncTableSelectButton();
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
  if (!CAN_SEAT_EDIT) return; // G37：座位通知只送給能調整座位的人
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
  if (!seatNotifyShown && !PENDING_GUEST_ID && CAN_SEAT_EDIT) {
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
<script src="/wedding/assets/js/seating-floorplan.js?v=g37"></script>
</div></div>
</body></html>
