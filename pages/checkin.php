<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermission('checkin');
$pageTitle = '現場報到';
$pageStyles = ['admin-lists.css','cakes.css'];
$db  = getDB();
$wid = currentWeddingId();

// G39：婉拒且未報到者不計入應到人數
$s = $db->prepare("SELECT COUNT(*) AS total, SUM(checked_in=1) AS ci FROM guests WHERE wedding_id=? AND (checked_in=1 OR COALESCE(rsvp_status,'')<>'declined')");
$s->execute([$wid]);
$s = $s->fetch();

require_once __DIR__ . '/../includes/layout.php';
?>

<div class="topbar admin-topbar">
  <h2>現場報到</h2>
<details class="admin-tools"><summary class="btn" aria-label="報到功能選單"><i class="ti ti-adjustments-horizontal" aria-hidden="true"></i> 功能</summary><div class="admin-tools-menu"><button type="button" onclick="this.closest('details').open=false;openScanModal()">掃描 QR 報到</button><button type="button" onclick="this.closest('details').open=false;openModal('modal-manual')">手動報到</button></div></details>
</div>

<div class="content admin-list-content" data-kind="checkin">
<div id="admin-list-frozen" class="admin-list-frozen">
  <div class="stats-row admin-checkin-stats" id="admin-list-stats">
    <div class="stat-card"><div class="stat-label">已報到</div><div class="stat-value" id="ci-in" style="color:#3B6D11"><?= (int)$s['ci'] ?></div><div class="stat-sub">人</div></div>
    <div class="stat-card"><div class="stat-label">未到</div><div class="stat-value" id="ci-out"><?= $s['total'] - (int)$s['ci'] ?></div><div class="stat-sub">人</div></div>
    <div class="stat-card"><div class="stat-label">報到率</div><div class="stat-value" id="ci-rate"><?= $s['total'] > 0 ? round($s['ci']/$s['total']*100) : 0 ?>%</div></div>

  </div>

<div class="admin-list-tools"><i class="ti ti-search" aria-hidden="true"></i><input id="ci-q" placeholder="搜尋賓客姓名…" aria-label="搜尋賓客姓名"><button type="button" class="btn" id="admin-filter-open">篩選</button></div><div id="admin-list-summary" class="admin-list-summary" aria-live="polite" hidden></div><div id="admin-list-error" class="admin-inline-error" role="alert"></div>
</div>
  <!-- 報到記錄 -->
  <div class="card admin-list-card">
    <table class="admin-list-table">
      <thead><tr><th class="ci-name">賓客／報到時間</th><th class="ci-table">桌次</th><th class="ci-cakes">實領</th><th class="ci-checkin">報到</th><th class="ci-actions">操作</th></tr></thead>
      <tbody id="ci-log"></tbody>
    </table>
  </div>
</div>

<!-- 手動報到 Modal -->
<div class="modal-overlay" id="modal-manual">
  <div class="modal">
    <h3>手動報到</h3>
    <div class="form-group">
      <label>搜尋賓客姓名</label>
      <input type="text" id="m-q" placeholder="輸入姓名..." oninput="searchManual()">
    </div>
    <div id="m-results" style="max-height:260px;overflow-y:auto"></div>
    <div class="modal-footer"><button class="btn" onclick="closeModal('modal-manual')">關閉</button></div>
  </div>
</div>

<!-- 掃描 QR 報到 Modal -->
<div class="modal-overlay" id="modal-scan">
  <div class="modal">
    <h3>掃描賓客專屬 QR Code</h3>
    <div id="scan-reader" style="width:100%;border-radius:8px;overflow:hidden;display:none"></div>
    <div id="scan-hint" style="padding:20px;text-align:center;color:#8A7D6A;font-size:13px">請允許相機權限，將 QR Code 對準畫面</div>
    <div id="scan-result" style="display:none;padding:14px;background:#F8F4EC;border-radius:8px;margin-top:12px">
      <div id="scan-name" style="font-size:18px;font-weight:500;margin-bottom:6px"></div>
      <div id="scan-detail" style="font-size:13px;color:#74695C;line-height:1.9"></div>
      <div style="margin-top:12px;display:flex;gap:8px">
        <button class="btn btn-primary" id="scan-checkin-btn" onclick="doScanCheckin()">確認報到</button>
        <button class="btn" onclick="resetScan()">重新掃描</button>
      </div>
    </div>
    <div class="modal-footer"><button class="btn" onclick="closeScanModal()">關閉</button></div>
  </div>
</div>

<!-- 沒有座位安排權限時，點「待分配」顯示這個，不再跳轉到座位安排頁 -->
<div class="modal-overlay" id="modal-seat-notified">
  <div class="modal center">
    <div class="icon"><i class="ti ti-circle-check"></i></div>
    <h3>已記錄</h3>
    <p>這位賓客的座位安排需求已經記錄下來，負責安排座位的人員會看到通知並協助安排，請賓客稍候。</p>
    <button class="btn btn-primary" onclick="closeModal('modal-seat-notified')" style="width:100%;justify-content:center">我知道了</button>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script>
const CSRF = <?= json_encode(csrfToken()) ?>;
const CAN_SEATS = <?= json_encode(hasSeatEditPermission()) ?>; // G37：有座位安排＋編輯權限才跳到座位頁安排
const CAKE_CAN_EDIT = <?= json_encode(hasEditPermission()) ?>;

async function api(body) {
  const res = await fetch('/wedding/api/checkin.php', {
    method:'POST',
    headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},
    body: JSON.stringify({csrf:CSRF,...body})
  });
  return res.json();
}

function esc(s){ return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
// G33：桌次文字（主桌／飯店桌號；仍有人數未排一般桌時加「待分配」）
function ciSeatText(g){ if (g.seat_label === undefined) return g.table_name || '待分配'; return ((g.seat_label || '') + (g.seat_pending ? (g.seat_label ? '＋' : '') + '待分配' : '')) || '—'; }

async function searchCheckin() {
  if (!document.getElementById('ci-results')) return;
  const q = document.getElementById('ci-q').value.trim();
  if (!q) { document.getElementById('ci-results').innerHTML=''; return; }
  const res = await fetch(`/wedding/api/checkin.php?q=${encodeURIComponent(q)}`);
  const data = await res.json();
  if (!data.ok) return;
  document.getElementById('ci-results').innerHTML = data.data.length
    ? data.data.map(g=>`
      <div style="display:flex;align-items:center;justify-content:space-between;padding:10px 16px;border-top:0.5px solid #E6DCC8">
        <div>
          <strong style="font-weight:500">${esc(g.name)}</strong>
          <span style="font-size:12px;color:#8A7D6A;margin-left:8px">${esc(ciSeatText(g))}</span>
        </div>
        ${g.checked_in=='1'
          ? '<span class="badge badge-green">已報到</span>'
          : `<button class="btn btn-sm btn-primary" onclick="doCheckin(${g.id})">報到</button>`
        }
      </div>`).join('')
    : '<div style="padding:16px;color:#8A7D6A;font-size:13px">找不到此賓客</div>';
}

// G22R2：報到一律同時登記喜餅領取；手動報到先開喜餅確認框（預填設定盒數），確認後才報到
async function doCheckin(id) {
  if (window.CakeUI) return CakeUI.manualCheckin(id, () => { searchCheckin(); searchManual(); });
  const r = await api({action:'checkin', id});
  if (r.ok) { loadLog(); updateStats(); searchCheckin(); searchManual(); }
  else { alert(r.error); if (r.already) { loadLog(); updateStats(); searchCheckin(); searchManual(); } }   // 2026-10-19：已報到時一併更新畫面
}

async function undoCheckin(id) {
  if (!confirm('取消此賓客的報到記錄？已登記的喜餅領取也會一併清除，剩餘喜餅會加回。')) return;
  const r = await api({action:'undo', id});
  if (r.ok) { loadLog(); updateStats(); }
  else alert(r.error);
}

async function searchManual() {
  const q = document.getElementById('m-q').value.trim();
  if (!q) { document.getElementById('m-results').innerHTML=''; return; }
  const res = await fetch(`/wedding/api/checkin.php?q=${encodeURIComponent(q)}`);
  const data = await res.json();
  if (!data.ok) return;
  document.getElementById('m-results').innerHTML = data.data.length
    ? data.data.map(g=>`
      <div style="display:flex;align-items:center;justify-content:space-between;padding:10px 0;border-bottom:0.5px solid #E6DCC8">
        <div>
          <strong style="font-weight:500">${esc(g.name)}</strong>
          <span style="font-size:12px;color:#8A7D6A;margin-left:8px">${esc(ciSeatText(g))}</span>
        </div>
        ${g.checked_in=='1'
          ? '<span class="badge badge-green">已報到</span>'
          : `<button class="btn btn-sm btn-primary" onclick="doCheckin(${g.id})">報到</button>`
        }
      </div>`).join('')
    : '<div style="padding:16px;color:#8A7D6A;font-size:13px">找不到此賓客</div>';
}

function goAssignSeat(id) {
  if (CAN_SEATS) {
    location.href = '/wedding/pages/seats.php?assign_guest=' + id + '&from=checkin';
  } else {
    openModal('modal-seat-notified');
  }
}

function loadLog() { return adminListView.load(); }
function updateStats() { /* loadLog refreshes both list and all statistics together. */ }

let scanInstance = null;
let scanGuestId  = null;

function openScanModal() {
  openModal('modal-scan');
  resetScan();
}

function startScanCamera() {
  if (scanInstance) return;
  scanInstance = new Html5Qrcode('scan-reader');
  scanInstance.start(
    { facingMode: 'environment' },
    { fps: 10, qrbox: 220 },
    onScanSuccess,
    () => {}
  ).catch(() => {
    document.getElementById('scan-hint').textContent = '無法開啟相機，請確認已允許相機權限';
  });
}

function stopScanCamera() {
  if (scanInstance) {
    scanInstance.stop().then(() => scanInstance.clear()).catch(() => {});
    scanInstance = null;
  }
}

function closeScanModal() {
  stopScanCamera();
  closeModal('modal-scan');
}

async function onScanSuccess(decodedText) {
  stopScanCamera();
  document.getElementById('scan-reader').style.display = 'none';
  document.getElementById('scan-hint').style.display = 'none';

  const res = await fetch(`/wedding/api/checkin.php?token=${encodeURIComponent(decodedText)}`);
  const data = await res.json();

  if (!data.ok) {
    document.getElementById('scan-hint').style.display = 'block';
    document.getElementById('scan-hint').textContent = data.error || '查無此 QR Code 對應的賓客資料，請改用手動報到';
    return;
  }

  const g = data.data;
  scanGuestId = g.id;
  document.getElementById('scan-name').textContent = g.name;
  const scanEventLabel = g.event_type === 'full' ? '證婚＋晚宴' : '僅晚宴';
  const scanMealLabel = g.meal_pref === 'vegetarian'
    ? '素食'
    : (g.meal_pref === 'mixed' ? ('葷 ' + (g.meat_count||0) + ' 人／素 ' + (g.veg_count||0) + ' 人') : '葷食');
  document.getElementById('scan-detail').innerHTML = `
    電話：${esc(g.phone || '—')}<br>
    來自：${esc(g.relation || '—')}<br>
    活動類型：${scanEventLabel}<br>
    桌次：${esc(ciSeatText(g))}<br>
    ${CakeUI.scanBox(g)}
    出席人數：${g.headcount || 1} 人<br>
    餐點：${scanMealLabel}<br>
    嬰兒座椅：${g.baby_seat == '1' ? (g.baby_seat_count || 1) + ' 張' : '不需要'}<br>
    紙本喜帖：${g.mail_invite == '1' ? '需要寄送' : '不需要'}<br>
    備註：${esc(g.note || '—')}
  `;
  document.getElementById('scan-checkin-btn').textContent = g.checked_in == '1' ? '儲存領取數量' : '確認報到';
  document.getElementById('scan-checkin-btn').disabled = g.received_boxes !== null && !CAKE_CAN_EDIT;
  document.getElementById('scan-result').style.display = 'block';
}

async function doScanCheckin() {
  if (window.CakeUI) return CakeUI.submitScan();
  if (!scanGuestId) return;
  const r = await api({action:'checkin', id: scanGuestId});
  if (r.ok || r.already) {   // 2026-10-19：已報到時按鈕同樣顯示「已報到」並更新畫面
    if (r.already) alert(r.error);
    document.getElementById('scan-checkin-btn').textContent = '已報到';
    document.getElementById('scan-checkin-btn').disabled = true;
    loadLog(); updateStats(); searchCheckin(); searchManual();
  } else alert(r.error);
}

function resetScan() {
  scanGuestId = null;
  document.getElementById('scan-result').style.display = 'none';
  document.getElementById('scan-hint').style.display = 'block';
  document.getElementById('scan-hint').textContent = '請允許相機權限，將 QR Code 對準畫面';
  document.getElementById('scan-reader').style.display = 'block';
  startScanCamera();
}

function openModal(id){ document.getElementById(id).classList.add('open'); }
function closeModal(id){ document.getElementById(id).classList.remove('open'); }

</script>
<dialog id="admin-list-dialog" class="admin-list-dialog" aria-labelledby="admin-dialog-title"><h3 id="admin-dialog-title" tabindex="-1" autofocus></h3><div id="admin-dialog-body"></div><div id="admin-dialog-actions" class="admin-dialog-actions"></div></dialog>
<script src="/wedding/assets/js/cakes.js?v=<?= filemtime(__DIR__ . '/../assets/js/cakes.js') ?>"></script>
<script src="/wedding/assets/js/admin-lists.js?v=<?= filemtime(__DIR__ . '/../assets/js/admin-lists.js') ?>"></script>
<script>CakeUI.initCheckin();</script>
</div></div>
</body></html>
