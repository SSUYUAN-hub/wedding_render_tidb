<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermission('checkin');
$pageTitle = '現場報到';
$db  = getDB();
$wid = currentWeddingId();

$s = $db->prepare("SELECT COUNT(*) AS total, SUM(checked_in=1) AS ci FROM guests WHERE wedding_id=?");
$s->execute([$wid]);
$s = $s->fetch();

require_once __DIR__ . '/../includes/layout.php';
?>

<div class="topbar">
  <h2>現場報到</h2>
  <div class="topbar-actions">
    <button class="btn btn-primary" onclick="openScanModal()">
      <i class="ti ti-qrcode"></i> 掃描 QR 報到
    </button>
    <button class="btn" onclick="openModal('modal-manual')">
      <i class="ti ti-user-check"></i> 手動報到
    </button>
  </div>
</div>

<div class="content">
  <div class="stats-row">
    <div class="stat-card"><div class="stat-label">已報到</div><div class="stat-value" id="ci-in" style="color:#3B6D11"><?= (int)$s['ci'] ?></div><div class="stat-sub">人</div></div>
    <div class="stat-card"><div class="stat-label">未到</div><div class="stat-value" id="ci-out"><?= $s['total'] - (int)$s['ci'] ?></div><div class="stat-sub">人</div></div>
    <div class="stat-card"><div class="stat-label">到場率</div><div class="stat-value" id="ci-rate"><?= $s['total'] > 0 ? round($s['ci']/$s['total']*100) : 0 ?>%</div></div>
    <div class="stat-card"><div class="stat-label">狀態</div><div class="stat-value" style="font-size:14px;color:#9C7F52">進行中</div></div>
  </div>

  <!-- 搜尋報到 -->
  <div class="card" style="margin-bottom:16px">
    <div class="search-bar">
      <i class="ti ti-search" style="color:#8A7D6A"></i>
      <input type="text" id="ci-q" placeholder="輸入賓客姓名快速報到..." oninput="searchCheckin()">
    </div>
    <div id="ci-results"></div>
  </div>

  <!-- 報到記錄 -->
  <div class="card">
    <div class="card-header"><h3>報到記錄</h3><span style="font-size:12px;color:#8A7D6A">最新在上</span></div>
    <table>
      <thead><tr><th>姓名</th><th>桌次</th><th>報到時間</th><th>操作</th></tr></thead>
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
    <p>這位賓客的座位安排需求已經記錄下來，有座位安排權限的人員會看到通知並協助安排，請賓客稍候。</p>
    <button class="btn btn-primary" onclick="closeModal('modal-seat-notified')" style="width:100%;justify-content:center">我知道了</button>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script>
const CSRF = <?= json_encode(csrfToken()) ?>;
const CAN_SEATS = <?= json_encode(hasPermission('seats')) ?>;

async function api(body) {
  const res = await fetch('/wedding/api/checkin.php', {
    method:'POST',
    headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},
    body: JSON.stringify({csrf:CSRF,...body})
  });
  return res.json();
}

function esc(s){ return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

async function searchCheckin() {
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
          <span style="font-size:12px;color:#8A7D6A;margin-left:8px">${esc(g.table_name||'待分配')}</span>
        </div>
        ${g.checked_in=='1'
          ? '<span class="badge badge-green">已報到</span>'
          : `<button class="btn btn-sm btn-primary" onclick="doCheckin(${g.id})">報到</button>`
        }
      </div>`).join('')
    : '<div style="padding:16px;color:#8A7D6A;font-size:13px">找不到此賓客</div>';
}

async function doCheckin(id) {
  const r = await api({action:'checkin', id});
  if (r.ok) { loadLog(); updateStats(); searchCheckin(); searchManual(); }
  else { alert(r.error); if (r.already) { loadLog(); updateStats(); searchCheckin(); searchManual(); } }   // 2026-10-19：已報到時一併更新畫面
}

async function undoCheckin(id) {
  if (!confirm('取消此賓客的報到記錄？')) return;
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
          <span style="font-size:12px;color:#8A7D6A;margin-left:8px">${esc(g.table_name||'待分配')}</span>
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

async function loadLog() {
  const res = await fetch('/wedding/api/checkin.php?log=1');
  const data = await res.json();
  if (!data.ok) return;
  const tbody = document.getElementById('ci-log');
  tbody.innerHTML = data.data.length
    ? data.data.map(g=>`<tr>
        <td><strong style="font-weight:500">${esc(g.name)}</strong></td>
        <td>${g.table_name ? esc(g.table_name) : `<button class="btn-unassigned" onclick="goAssignSeat(${g.id})">待分配</button>`}</td>
        <td style="color:#8A7D6A;font-size:12px">${esc(g.checked_in_at||'')}</td>
        <td><button class="btn btn-sm" onclick="undoCheckin(${g.id})">取消報到</button></td>
      </tr>`).join('')
    : '<tr><td colspan="4" style="text-align:center;color:#8A7D6A;padding:20px">尚無報到記錄</td></tr>';
}

async function updateStats() {
  const res = await fetch('/wedding/api/checkin.php?stats=1');
  const data = await res.json();
  if (!data.ok) return;
  const {total, ci} = data.data;
  document.getElementById('ci-in').textContent  = ci;
  document.getElementById('ci-out').textContent  = total - ci;
  document.getElementById('ci-rate').textContent = total > 0 ? Math.round(ci/total*100)+'%' : '0%';
}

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
    桌次：${esc(g.table_name || '待分配')}<br>
    出席人數：${g.headcount || 1} 人<br>
    餐點：${scanMealLabel}<br>
    嬰兒座椅：${g.baby_seat == '1' ? (g.baby_seat_count || 1) + ' 張' : '不需要'}<br>
    紙本喜帖：${g.mail_invite == '1' ? '需要寄送' : '不需要'}<br>
    備註：${esc(g.note || '—')}
  `;
  document.getElementById('scan-checkin-btn').textContent = g.checked_in == '1' ? '已報到' : '確認報到';
  document.getElementById('scan-checkin-btn').disabled = g.checked_in == '1';
  document.getElementById('scan-result').style.display = 'block';
}

async function doScanCheckin() {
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

loadLog();
</script>
</div></div>
</body></html>
