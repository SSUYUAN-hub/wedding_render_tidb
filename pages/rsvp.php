<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermission('rsvp');
$pageTitle = 'RSVP 邀請';
$db  = getDB();
$wid = currentWeddingId();

$w = $db->prepare("SELECT * FROM weddings WHERE id=?");
$w->execute([$wid]);
$w = $w->fetch();

$s = $db->prepare("SELECT rsvp_status, COUNT(*) AS cnt FROM guests WHERE wedding_id=? GROUP BY rsvp_status");
$s->execute([$wid]);
$rows    = $s->fetchAll();
$statMap = array_column($rows, 'cnt', 'rsvp_status');
$total   = array_sum($statMap);

// G3（2026-10-23）：出席者來源改依賓客分類判斷男方／女方（規則見 includes/guest_side.php），數字為已確認出席的人數
require_once __DIR__ . '/../includes/guest_side.php';
$side = $db->prepare("SELECT
    COALESCE(SUM(CASE WHEN " . guest_side_cond('男方') . " THEN g.headcount ELSE 0 END),0) AS groom,
    COALESCE(SUM(CASE WHEN " . guest_side_cond('女方') . " THEN g.headcount ELSE 0 END),0) AS bride
    FROM guests g" . guest_side_join() . "WHERE g.wedding_id=? AND g.rsvp_status='confirmed'");
$side->execute([$wid]);
$sr = $side->fetch();
$sideMap = ['男方親友' => (int)$sr['groom'], '女方親友' => (int)$sr['bride']];

$mealRow = $db->prepare("SELECT
    COALESCE(SUM(CASE WHEN meal_pref='normal' THEN headcount WHEN meal_pref='mixed' THEN meat_count ELSE 0 END),0) AS meat,
    COALESCE(SUM(CASE WHEN meal_pref='vegetarian' THEN headcount WHEN meal_pref='mixed' THEN veg_count ELSE 0 END),0) AS veg
    FROM guests WHERE wedding_id=? AND rsvp_status='confirmed'");
$mealRow->execute([$wid]);
$mealRow   = $mealRow->fetch();
$meatTotal = (int)$mealRow['meat'];
$vegTotal  = (int)$mealRow['veg'];

// G4（2026-10-25）：活動類型改用已確認出席的人數合計（原本是回覆筆數）
$event = $db->prepare("SELECT event_type, COALESCE(SUM(headcount),0) AS cnt FROM guests WHERE wedding_id=? AND rsvp_status='confirmed' GROUP BY event_type");
$event->execute([$wid]);
$eventMap = array_column($event->fetchAll(), 'cnt', 'event_type');

$baby = $db->prepare("SELECT COUNT(*) AS families, COALESCE(SUM(baby_seat_count),0) AS seats FROM guests WHERE wedding_id=? AND rsvp_status='confirmed' AND baby_seat=1");
$baby->execute([$wid]);
$babyRow = $baby->fetch();

$mailNeed = $db->prepare("SELECT COUNT(*) AS cnt FROM guests WHERE wedding_id=? AND rsvp_status='confirmed' AND mail_invite=1");
$mailNeed->execute([$wid]);
$mailNeed = (int)$mailNeed->fetchColumn();

$headcount = $db->prepare("SELECT COALESCE(SUM(headcount),0) AS total FROM guests WHERE wedding_id=? AND rsvp_status='confirmed'");
$headcount->execute([$wid]);
$headcount = (int)$headcount->fetchColumn();

$host    = (isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'];
$rsvpUrl = $host . '/wedding/rsvp-form.php';

require_once __DIR__ . '/../includes/layout.php';
?>

<div class="topbar">
  <h2>RSVP 邀請</h2>
  <button class="btn" onclick="window.open('<?= htmlspecialchars($rsvpUrl) ?>', '_blank')">
    <i class="ti ti-external-link"></i> 預覽問卷
  </button>
</div>

<div class="content">

  <div class="stats-row" style="grid-template-columns:repeat(4,1fr)">
    <div class="stat-card"><div class="stat-label">總邀請</div><div class="stat-value"><?= $total ?></div><div class="stat-sub">人</div></div>
    <div class="stat-card"><div class="stat-label">確認出席</div><div class="stat-value" style="color:#3B6D11"><?= $statMap['confirmed']??0 ?></div></div>
    <div class="stat-card"><div class="stat-label">待回覆</div><div class="stat-value" style="color:#854F0B"><?= $statMap['pending']??0 ?></div></div>
    <div class="stat-card"><div class="stat-label">預計出席人數</div><div class="stat-value" style="color:#7A6547"><?= $headcount ?></div><div class="stat-sub">含同行</div></div>
  </div>

  <div class="grid2">
    <div class="card">
      <div class="card-header"><h3>邀請連結 & QR Code</h3></div>
      <div style="padding:20px">
        <div style="display:flex;gap:20px;align-items:flex-start">
          <div>
            <div id="qr-canvas"></div>
            <div style="text-align:center;margin-top:8px">
              <button class="btn btn-sm" onclick="downloadQR()"><i class="ti ti-download"></i> 下載 QR Code</button>
            </div>
          </div>
          <div style="flex:1">
            <div style="font-size:12px;color:#8A7D6A;margin-bottom:8px">問卷連結</div>
            <div style="background:#F8F4EC;border-radius:6px;padding:10px 12px;font-size:12px;color:#9C7F52;word-break:break-all;margin-bottom:12px"><?= htmlspecialchars($rsvpUrl) ?></div>
            <button class="btn btn-sm" onclick="copyUrl()"><i class="ti ti-copy"></i> 複製連結</button>
            <div style="margin-top:16px;padding-top:16px;border-top:.5px solid #E6DCC8;font-size:12px;color:#8A7D6A;line-height:1.8">
              <i class="ti ti-info-circle" style="vertical-align:-2px"></i>
              賓客無需安裝 App<br>掃碼或點連結即可填寫<br>回覆後自動同步到賓客管理
            </div>
          </div>
        </div>
      </div>
    </div>

    <div class="card">
      <div class="card-header"><h3>回覆統計</h3></div>
      <div style="padding:16px">
        <div style="margin-bottom:20px">
          <div style="display:flex;justify-content:space-between;font-size:12px;color:#8A7D6A;margin-bottom:6px">
            <span>回覆率</span>
            <span><?= $total > 0 ? round((($statMap['confirmed']??0)+($statMap['declined']??0))/$total*100) : 0 ?>%</span>
          </div>
          <div class="progress" style="height:6px">
            <div class="progress-bar" style="width:<?= $total > 0 ? round((($statMap['confirmed']??0)+($statMap['declined']??0))/$total*100) : 0 ?>%;background:#9C7F52"></div>
          </div>
        </div>
        <div style="margin-bottom:16px">
          <div style="font-size:12px;color:#8A7D6A;margin-bottom:8px">出席者來源</div>
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
            <a href="/wedding/pages/rsvp_field.php?field=side_groom" style="text-decoration:none;color:inherit;display:block;padding:10px;background:#F8F4EC;border-radius:8px;text-align:center;cursor:pointer;transition:background .15s ease,transform .15s ease,box-shadow .15s ease" onmouseover="this.style.background='#F0E7D4';this.style.transform='translateY(-2px)';this.style.boxShadow='0 4px 10px rgba(26,23,16,0.08)'" onmouseout="this.style.background='#F8F4EC';this.style.transform='';this.style.boxShadow='none'">
              <div style="font-size:18px;font-weight:500"><?= $sideMap['男方親友']??0 ?></div>
              <div style="font-size:11px;color:#8A7D6A">男方親友</div>
            </a>
            <a href="/wedding/pages/rsvp_field.php?field=side_bride" style="text-decoration:none;color:inherit;display:block;padding:10px;background:#F8F4EC;border-radius:8px;text-align:center;cursor:pointer;transition:background .15s ease,transform .15s ease,box-shadow .15s ease" onmouseover="this.style.background='#F0E7D4';this.style.transform='translateY(-2px)';this.style.boxShadow='0 4px 10px rgba(26,23,16,0.08)'" onmouseout="this.style.background='#F8F4EC';this.style.transform='';this.style.boxShadow='none'">
              <div style="font-size:18px;font-weight:500"><?= $sideMap['女方親友']??0 ?></div>
              <div style="font-size:11px;color:#8A7D6A">女方親友</div>
            </a>
          </div>
        </div>
        <div style="margin-bottom:16px">
          <div style="font-size:12px;color:#8A7D6A;margin-bottom:8px">活動類型（人數）</div>
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
            <a href="/wedding/pages/rsvp_field.php?field=event_full" style="text-decoration:none;color:inherit;display:block;padding:10px;background:#F8F4EC;border-radius:8px;text-align:center;cursor:pointer;transition:background .15s ease,transform .15s ease,box-shadow .15s ease" onmouseover="this.style.background='#F0E7D4';this.style.transform='translateY(-2px)';this.style.boxShadow='0 4px 10px rgba(26,23,16,0.08)'" onmouseout="this.style.background='#F8F4EC';this.style.transform='';this.style.boxShadow='none'">
              <div style="font-size:18px;font-weight:500"><?= $eventMap['full']??0 ?></div>
              <div style="font-size:11px;color:#8A7D6A">證婚＋晚宴</div>
            </a>
            <a href="/wedding/pages/rsvp_field.php?field=event_dinner" style="text-decoration:none;color:inherit;display:block;padding:10px;background:#F8F4EC;border-radius:8px;text-align:center;cursor:pointer;transition:background .15s ease,transform .15s ease,box-shadow .15s ease" onmouseover="this.style.background='#F0E7D4';this.style.transform='translateY(-2px)';this.style.boxShadow='0 4px 10px rgba(26,23,16,0.08)'" onmouseout="this.style.background='#F8F4EC';this.style.transform='';this.style.boxShadow='none'">
              <div style="font-size:18px;font-weight:500"><?= $eventMap['dinner']??0 ?></div>
              <div style="font-size:11px;color:#8A7D6A">僅晚宴</div>
            </a>
          </div>
        </div>
        <div style="margin-bottom:16px">
          <div style="font-size:12px;color:#8A7D6A;margin-bottom:8px">餐點偏好（人數）</div>
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
            <a href="/wedding/pages/rsvp_field.php?field=meal_meat" style="text-decoration:none;color:inherit;display:block;padding:10px;background:#F8F4EC;border-radius:8px;text-align:center;cursor:pointer;transition:background .15s ease,transform .15s ease,box-shadow .15s ease" onmouseover="this.style.background='#F0E7D4';this.style.transform='translateY(-2px)';this.style.boxShadow='0 4px 10px rgba(26,23,16,0.08)'" onmouseout="this.style.background='#F8F4EC';this.style.transform='';this.style.boxShadow='none'">
              <div style="font-size:18px;font-weight:500"><?= $meatTotal ?></div>
              <div style="font-size:11px;color:#8A7D6A">葷食</div>
            </a>
            <a href="/wedding/pages/rsvp_field.php?field=meal_veg" style="text-decoration:none;color:inherit;display:block;padding:10px;background:#F8F4EC;border-radius:8px;text-align:center;cursor:pointer;transition:background .15s ease,transform .15s ease,box-shadow .15s ease" onmouseover="this.style.background='#F0E7D4';this.style.transform='translateY(-2px)';this.style.boxShadow='0 4px 10px rgba(26,23,16,0.08)'" onmouseout="this.style.background='#F8F4EC';this.style.transform='';this.style.boxShadow='none'">
              <div style="font-size:18px;font-weight:500"><?= $vegTotal ?></div>
              <div style="font-size:11px;color:#8A7D6A">素食</div>
            </a>
          </div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
          <a href="/wedding/pages/rsvp_field.php?field=baby_seat" style="text-decoration:none;color:inherit;display:block;cursor:pointer">
            <div style="font-size:12px;color:#8A7D6A;margin-bottom:8px;text-align:left">嬰兒座椅需求</div>
            <div style="padding:10px;background:#F8F4EC;border-radius:8px;text-align:center;transition:background .15s ease,transform .15s ease,box-shadow .15s ease" onmouseover="this.style.background='#F0E7D4';this.style.transform='translateY(-2px)';this.style.boxShadow='0 4px 10px rgba(26,23,16,0.08)'" onmouseout="this.style.background='#F8F4EC';this.style.transform='';this.style.boxShadow='none'">
              <div style="font-size:18px;font-weight:500"><?= (int)$babyRow['seats'] ?></div>
              <div style="font-size:11px;color:#8A7D6A">嬰兒座椅需求</div>
            </div>
          </a>
          <a href="/wedding/pages/rsvp_field.php?field=postal" style="text-decoration:none;color:inherit;display:block;cursor:pointer">
            <div style="font-size:12px;color:#8A7D6A;margin-bottom:8px;text-align:left">紙本喜帖需求</div>
            <div style="padding:10px;background:#F8F4EC;border-radius:8px;text-align:center;transition:background .15s ease,transform .15s ease,box-shadow .15s ease" onmouseover="this.style.background='#F0E7D4';this.style.transform='translateY(-2px)';this.style.boxShadow='0 4px 10px rgba(26,23,16,0.08)'" onmouseout="this.style.background='#F8F4EC';this.style.transform='';this.style.boxShadow='none'">
              <div style="font-size:18px;font-weight:500"><?= $mailNeed ?></div>
              <div style="font-size:11px;color:#8A7D6A">要寄送紙本</div>
            </div>
          </a>
        </div>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header">
      <h3>最新回覆</h3>
      <div style="display:flex;gap:8px">
        <?php if (hasEditPermission()): ?>
        <button class="select-toggle" id="select-toggle-btn" onclick="toggleSelectMode()"><i class="ti ti-checklist"></i> 多選</button>
        <?php endif; ?>
        <button class="btn btn-sm" onclick="location.reload()"><i class="ti ti-refresh"></i> 重新整理</button>
      </div>
    </div>
    <table id="rsvp-table">
      <thead><tr>
        <?php if (hasEditPermission()): ?><th class="bulk-static-col" style="width:34px"><input type="checkbox" class="bulk-chk" onclick="toggleSelectAll()"></th><?php endif; ?>
        <th style="text-align:center">姓名</th><th style="text-align:center">電話</th><th class="col-secondary" style="text-align:center">活動類型</th><th class="col-secondary" style="text-align:center">關係</th><th class="col-secondary" style="text-align:center">出席人數</th><th class="col-secondary" style="text-align:center">餐點</th><th class="col-secondary" style="text-align:center">嬰兒座椅</th><th class="col-secondary" style="text-align:center">紙本喜帖</th><th class="col-secondary">備註</th><th class="col-secondary" style="text-align:center">回覆時間</th><th style="text-align:center">操作</th></tr></thead>
      <tbody>
        <?php
        $recent = $db->prepare("SELECT * FROM guests WHERE wedding_id=? AND rsvp_status='confirmed' ORDER BY (rsvp_replied_at IS NULL), rsvp_replied_at DESC, created_at DESC LIMIT 50");   // N3（2026-10-21）：依回覆時間排序
        $recent->execute([$wid]);
        foreach ($recent->fetchAll() as $g):
          $mealLabel = '葷食'; $mealBadge = 'badge-gray';
          if ($g['meal_pref'] === 'vegetarian') { $mealLabel = '素食'; $mealBadge = 'badge-green'; }
          elseif ($g['meal_pref'] === 'mixed') { $mealLabel = '葷'.(int)$g['meat_count'].'／素'.(int)$g['veg_count']; $mealBadge = 'badge-amber'; }
          $eventLabel = $g['event_type']==='full' ? '證婚＋晚宴' : '僅晚宴';
          $eventBadge = $g['event_type']==='full' ? 'badge-purple' : 'badge-gray';
        ?>
        <?php
          $repliedAt = $g['rsvp_replied_at'] ? date('m/d H:i', strtotime($g['rsvp_replied_at'])) : '尚未回覆';   // N3
          $mailInviteVal = $g['mail_invite'] ? '<span class="badge badge-purple">需要寄送</span>' : '—';
          $rowPairs = [
            '活動類型' => '<span class="badge '.$eventBadge.'">'.$eventLabel.'</span>',
            '來自'     => '<span class="badge badge-gray">'.htmlspecialchars($g['relation']??'—').'</span>',
            '出席人數' => (int)$g['headcount'].' 人',
            '餐點'     => '<span class="badge '.$mealBadge.'">'.$mealLabel.'</span>',
            '嬰兒座椅' => $g['baby_seat'] ? '<span class="badge badge-amber">'.(int)$g['baby_seat_count'].' 張</span>' : '—',
            '紙本喜帖' => $mailInviteVal,
            '備註'     => (htmlspecialchars($g['note']??'') ?: '—'),
            '回覆時間' => $repliedAt,
          ];
        ?>
        <tr>
          <?php if (hasEditPermission()): ?><td class="bulk-static-col" style="text-align:center"><input type="checkbox" class="bulk-chk" onchange="toggleRowSelect(<?= (int)$g['id'] ?>, this)"></td><?php endif; ?>
          <td style="text-align:center"><strong style="font-weight:500;"><?= htmlspecialchars($g['name']) ?></strong><?= !empty($g['rsvp_name']) ? '<div style="font-size:11px;color:#8A7D6A">表單填：'.htmlspecialchars($g['rsvp_name']).'</div>' : '' ?><?= $g['not_in_list']==1 ? ' <span class="badge badge-red" style="margin-left:4px">不在名單中</span>' : '' ?></td>
          <td style="color:#74695C;font-size:12px;text-align:center"><?= htmlspecialchars($g['phone']??'—') ?></td>
          <td class="col-secondary" style="text-align:center"><span class="badge <?= $eventBadge ?>"><?= $eventLabel ?></span></td>
          <td class="col-secondary" style="text-align:center"><span class="badge badge-gray"><?= htmlspecialchars($g['relation']??'—') ?></span></td>
          <td class="col-secondary" style="text-align:center"><?= (int)$g['headcount'] ?> 人</td>
          <td class="col-secondary" style="text-align:center"><span class="badge <?= $mealBadge ?>"><?= $mealLabel ?></span></td>
          <td class="col-secondary" style="text-align:center"><?= $g['baby_seat'] ? '<span class="badge badge-amber">'.(int)$g['baby_seat_count'].' 張</span>' : '—' ?></td>
          <td class="col-secondary" style="text-align:center"><?= $mailInviteVal ?></td>
          <td class="col-secondary col-note" style="color:#8A7D6A;font-size:12px"><?= htmlspecialchars($g['note']??'—') ?: '—' ?></td>
          <td class="col-secondary" style="text-align:center;color:#8A7D6A;font-size:12px"><?= $repliedAt ?></td>
          <td style="text-align:center;vertical-align:middle"><div style="display:flex;gap:6px;flex-wrap:wrap;justify-content:center">
            <button class="btn btn-sm" data-detail="<?= htmlspecialchars(json_encode($rowPairs, JSON_UNESCAPED_UNICODE), ENT_QUOTES) ?>" data-title="<?= htmlspecialchars($g['name']) ?>" onclick="showDetailModal(this)">詳細</button>
            <?php if (hasEditPermission()): ?>
            <button class="btn btn-sm btn-danger" onclick="delGuest(<?= $g['id'] ?>)">移除</button>
            <?php endif; ?>
          </div></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

</div>

<div class="bulkbar" id="bulk-bar" style="display:none">
  <span>已選取 <b id="bulk-count">0</b> 筆</span>
  <button class="btn-link" onclick="toggleSelectAll()">全選本頁</button>
  <button class="btn-del" onclick="bulkDeleteGuests()"><i class="ti ti-trash"></i> 移除已選取</button>
  <button class="btn-link" onclick="exitSelectMode()">取消</button>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
const CSRF    = <?= json_encode(csrfToken()) ?>;
const rsvpUrl = <?= json_encode($rsvpUrl) ?>;

new QRCode(document.getElementById('qr-canvas'), {
  text: rsvpUrl, width: 140, height: 140,
  colorDark: '#1A1710', colorLight: '#ffffff',
  correctLevel: QRCode.CorrectLevel.H
});

function copyUrl() {
  navigator.clipboard.writeText(rsvpUrl).then(() => alert('連結已複製！'));
}

function downloadQR() {
  const el = document.querySelector('#qr-canvas canvas') || document.querySelector('#qr-canvas img');
  if (!el) return;
  const a = document.createElement('a');
  a.href     = el.tagName === 'CANVAS' ? el.toDataURL('image/png') : el.src;
  a.download = 'wedding-rsvp-qrcode.png';
  a.click();
}

async function delGuest(id) {
  if (!confirm('確定移除此筆回覆？')) return;
  const res = await fetch('/wedding/api/guests.php', {
    method: 'POST',
    headers: {'Content-Type':'application/json','X-CSRF-Token': CSRF},
    body: JSON.stringify({csrf: CSRF, action: 'delete', id})
  });
  const r = await res.json();
  if (r.ok) location.reload();
  else alert(r.error);
}

let selectMode = false;
let selectedIds = new Set();

function setSelectMode(on) {
  selectMode = on;
  selectedIds.clear();
  document.getElementById('select-toggle-btn')?.classList.toggle('active', selectMode);
  document.getElementById('rsvp-table').classList.toggle('select-mode', selectMode);
  document.querySelectorAll('#rsvp-table .bulk-chk').forEach(cb => cb.checked = false);
  document.querySelectorAll('#rsvp-table tbody tr').forEach(tr => tr.classList.remove('row-selected'));
  updateBulkBar();
}

function toggleSelectMode() { setSelectMode(!selectMode); }
function exitSelectMode() { setSelectMode(false); }

function toggleRowSelect(id, cb) {
  if (cb.checked) selectedIds.add(id); else selectedIds.delete(id);
  cb.closest('tr').classList.toggle('row-selected', cb.checked);
  updateBulkBar();
}

function toggleSelectAll() {
  const checkboxes = Array.from(document.querySelectorAll('#rsvp-table tbody td.bulk-static-col .bulk-chk'));
  const allSelected = checkboxes.length > 0 && checkboxes.every(cb => cb.checked);
  checkboxes.forEach(cb => {
    cb.checked = !allSelected;
    cb.dispatchEvent(new Event('change'));
  });
}

function updateBulkBar() {
  const bar = document.getElementById('bulk-bar');
  document.getElementById('bulk-count').textContent = selectedIds.size;
  bar.style.display = selectedIds.size > 0 ? 'flex' : 'none';
}

async function bulkDeleteGuests() {
  if (!selectedIds.size) return;
  if (!confirm(`確定要移除這 ${selectedIds.size} 筆回覆嗎？此操作無法復原。`)) return;
  const res = await fetch('/wedding/api/guests.php', {
    method: 'POST',
    headers: {'Content-Type':'application/json','X-CSRF-Token': CSRF},
    body: JSON.stringify({csrf: CSRF, action: 'bulk_delete', ids: Array.from(selectedIds)})
  });
  const r = await res.json();
  if (r.ok) location.reload();
  else alert(r.error);
}
</script>
</div></div>
</body></html>
