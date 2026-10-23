<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermission('rsvp');
$db  = getDB();
$wid = currentWeddingId();

$field = $_GET['field'] ?? '';
require_once __DIR__ . '/../includes/guest_side.php';   // G3（2026-10-23）

$defs = [
  // G3（2026-10-23）：男方／女方改依賓客分類判斷（規則見 includes/guest_side.php），與 RSVP 統計數字一致
  'side_groom'   => ['title' => '男方親友名單',     'where' => guest_side_cond('男方') . " AND rsvp_status='confirmed'"],
  'side_bride'   => ['title' => '女方親友名單',     'where' => guest_side_cond('女方') . " AND rsvp_status='confirmed'"],
  'event_full'   => ['title' => '證婚＋晚宴名單',   'where' => "event_type = 'full' AND rsvp_status='confirmed'"],
  'event_dinner' => ['title' => '僅晚宴名單',       'where' => "event_type = 'dinner' AND rsvp_status='confirmed'"],
  'meal_meat'    => ['title' => '葷食名單',         'where' => "meal_pref IN ('normal','mixed') AND rsvp_status='confirmed'"],
  'meal_veg'     => ['title' => '素食名單',         'where' => "meal_pref IN ('vegetarian','mixed') AND rsvp_status='confirmed'"],
  'baby_seat'    => ['title' => '嬰兒座椅名單',     'where' => "baby_seat=1 AND rsvp_status='confirmed'"],
  'postal'       => ['title' => '紙本喜帖寄送名單', 'where' => "mail_invite=1 AND rsvp_status='confirmed'"],
];

if (!isset($defs[$field])) {
  http_response_code(404);
  require_once __DIR__ . '/../includes/layout.php';
  echo '<div class="content"><div class="card" style="padding:40px;text-align:center;color:#8A7D6A">找不到這個統計項目</div></div>';
  echo '</div></div></body></html>';
  exit;
}

$pageTitle = $defs[$field]['title'];

$stmt = $db->prepare("SELECT g.* FROM guests g" . guest_side_join() . "WHERE g.wedding_id=? AND {$defs[$field]['where']} ORDER BY (rsvp_replied_at IS NULL), rsvp_replied_at DESC, created_at DESC");   // N3（2026-10-21）：依回覆時間排序
$stmt->execute([$wid]);
$guests = $stmt->fetchAll();

// 依欄位類型決定要多顯示哪一欄明細
$showBaby  = ($field === 'baby_seat');
$showMail  = ($field === 'postal');
$showMeal  = in_array($field, ['meal_meat','meal_veg']);
$showEvent = in_array($field, ['event_full','event_dinner']);
$showSide  = in_array($field, ['side_groom','side_bride']);

require_once __DIR__ . '/../includes/layout.php';
?>

<div class="topbar">
  <h2><?= htmlspecialchars($pageTitle) ?></h2>
  <button class="btn" id="btn-back-rsvp" onclick="goBackRsvp()"><i class="ti ti-arrow-left"></i> <span id="btn-back-rsvp-label">返回 RSVP 邀請</span></button>
</div>
<script>
function goBackRsvp() {
  var url = '/wedding/pages/rsvp.php';
  var btn = document.getElementById('btn-back-rsvp');
  var label = document.getElementById('btn-back-rsvp-label');
  var tries = 0;
  var maxTries = 3;
  btn.disabled = true;
  function attempt() {
    tries++;
    fetch(url, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (res) {
        if (res.ok) {
          location.href = url;
        } else if (tries < maxTries) {
          label.textContent = '重新連線中...';
          setTimeout(attempt, 900);
        } else {
          location.href = url;
        }
      })
      .catch(function () {
        if (tries < maxTries) {
          label.textContent = '重新連線中...';
          setTimeout(attempt, 900);
        } else {
          location.href = url;
        }
      });
  }
  attempt();
}
</script>

<div class="content">
  <div class="card">
    <div class="card-header"><h3>共 <?= count($guests) ?> 筆</h3></div>

    <?php if ($showMail): ?>
    <table>
      <thead>
        <tr>
          <th>姓名</th>
          <th style="text-align:center">出席人數</th>
          <th style="text-align:center">寄送狀態</th>
          <th>修改時間</th>
          <th>回覆時間</th>
        </tr>
      </thead>
      <tbody>
        <?php
        $mailStatusLabel = ['none' => '未送出', 'sent' => '已寄送', 'hand' => '親送'];
        $mailStatusCls   = ['none' => 'st-none', 'sent' => 'st-sent', 'hand' => 'st-hand'];
        foreach ($guests as $g):
          $detailPairs = [
            '收件人'   => htmlspecialchars($g['mail_recipient'] ?: '—'),
            '收件地址' => htmlspecialchars($g['mail_address'] ?: '—'),
            '電話'     => htmlspecialchars($g['phone'] ?: '—'),
            '關係'     => htmlspecialchars($g['relation'] ?: '—'),
          ];
          $mStatus   = $g['mail_status'] ?? 'none';
          $mUpdated  = $g['mail_status_updated_at'] ? date('m/d H:i', strtotime($g['mail_status_updated_at'])) : '—';
        ?>
        <tr class="row-click" data-detail="<?= htmlspecialchars(json_encode($detailPairs, JSON_UNESCAPED_UNICODE), ENT_QUOTES) ?>" data-title="<?= htmlspecialchars($g['name']) ?>" onclick="showDetailModal(this)">
          <td><strong style="font-weight:500"><?= htmlspecialchars($g['name']) ?></strong></td>
          <td style="text-align:center"><?= (int)$g['headcount'] ?> 人</td>
          <td style="text-align:center">
            <span class="status-wrap">
              <select class="status-select <?= $mailStatusCls[$mStatus] ?>" data-id="<?= (int)$g['id'] ?>" onclick="event.stopPropagation()" onchange="changeMailStatus(this)" <?= hasEditPermission() ? '' : 'disabled' ?>>
                <?php foreach ($mailStatusLabel as $val => $label): ?>
                <option value="<?= $val ?>" <?= $mStatus === $val ? 'selected' : '' ?>><?= $label ?></option>
                <?php endforeach; ?>
              </select>
              <span class="saved-flag" id="saved-<?= (int)$g['id'] ?>">已儲存</span>
            </span>
          </td>
          <td class="hint-col" id="updated-<?= (int)$g['id'] ?>" style="color:#8A7D6A;font-size:12px"><?= $mUpdated ?></td>
          <td style="color:#8A7D6A;font-size:12px"><?= $g['rsvp_replied_at'] ? date('m/d H:i', strtotime($g['rsvp_replied_at'])) : '尚未回覆' ?></td>
        </tr>
        <?php endforeach; ?>

        <?php if (!$guests): ?>
        <tr><td colspan="100%" style="text-align:center;color:#8A7D6A;padding:24px">目前沒有符合的資料</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
    <?php else: ?>
    <table>
      <thead>
        <tr>
          <th>姓名</th>
          <th>電話</th>
          <th style="text-align:center">出席人數</th>
          <?php if ($showSide): ?><th style="text-align:center">關係</th><?php endif; ?>
          <?php if ($showEvent): ?><th style="text-align:center">活動類型</th><?php endif; ?>
          <?php if ($showMeal): ?><th style="text-align:center">餐點</th><?php endif; ?>
          <?php if ($showBaby): ?><th style="text-align:center">座椅張數</th><?php endif; ?>
          <th>回覆時間</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($guests as $g): ?>
        <tr>
          <td><strong style="font-weight:500"><?= htmlspecialchars($g['name']) ?></strong></td>
          <td style="color:#74695C"><?= htmlspecialchars($g['phone'] ?: '—') ?></td>
          <td style="text-align:center"><?= (int)$g['headcount'] ?> 人</td>

          <?php if ($showSide): ?>
          <td style="text-align:center"><span class="badge badge-gray"><?= htmlspecialchars($g['relation']) ?></span></td>
          <?php endif; ?>

          <?php if ($showEvent): ?>
          <td style="text-align:center"><span class="badge <?= $g['event_type']==='full'?'badge-purple':'badge-gray' ?>"><?= $g['event_type']==='full'?'證婚＋晚宴':'僅晚宴' ?></span></td>
          <?php endif; ?>

          <?php if ($showMeal): ?>
          <td style="text-align:center">
            <?php if ($g['meal_pref'] === 'mixed'): ?>
              <span class="badge badge-amber"><?= $field==='meal_meat' ? '葷 '.(int)$g['meat_count'].' 人' : '素 '.(int)$g['veg_count'].' 人' ?>（葷素皆有）</span>
            <?php else: ?>
              <span class="badge <?= $g['meal_pref']==='vegetarian'?'badge-green':'badge-gray' ?>"><?= $g['meal_pref']==='vegetarian'?'素食':'葷食' ?> <?= (int)$g['headcount'] ?> 人</span>
            <?php endif; ?>
          </td>
          <?php endif; ?>

          <?php if ($showBaby): ?>
          <td style="text-align:center"><span class="badge badge-amber"><?= (int)$g['baby_seat_count'] ?> 張</span></td>
          <?php endif; ?>

          <td style="color:#8A7D6A;font-size:12px"><?= $g['rsvp_replied_at'] ? date('m/d H:i', strtotime($g['rsvp_replied_at'])) : '尚未回覆' ?></td>
        </tr>
        <?php endforeach; ?>

        <?php if (!$guests): ?>
        <tr><td colspan="100%" style="text-align:center;color:#8A7D6A;padding:24px">目前沒有符合的資料</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>

<?php if ($showMail): ?>
<script>
const MAIL_CSRF = <?= json_encode(csrfToken()) ?>;
const MAIL_STATUS_LABEL = { none: '未送出', sent: '已寄送', hand: '親送' };
const MAIL_STATUS_CLS   = { none: 'st-none', sent: 'st-sent', hand: 'st-hand' };

async function changeMailStatus(sel) {
  const id  = sel.dataset.id;
  const val = sel.value;
  const prevCls = sel.className;
  sel.className = 'status-select ' + MAIL_STATUS_CLS[val];
  sel.disabled = true;
  try {
    const res = await fetch('/wedding/api/guests.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': MAIL_CSRF },
      body: JSON.stringify({ csrf: MAIL_CSRF, action: 'update_mail_status', id, mail_status: val })
    });
    const r = await res.json();
    if (!r.ok) {
      alert(r.error || '儲存失敗');
      sel.className = prevCls;
      return;
    }
    const updatedCell = document.getElementById('updated-' + id);
    if (updatedCell) updatedCell.textContent = r.data.updated_at || '—';
    const flag = document.getElementById('saved-' + id);
    if (flag) {
      flag.classList.add('show');
      clearTimeout(flag._t);
      flag._t = setTimeout(() => flag.classList.remove('show'), 1200);
    }
  } catch (e) {
    alert('網路錯誤，請重試');
    sel.className = prevCls;
  } finally {
    sel.disabled = false;
  }
}
</script>
<?php endif; ?>

</div></div>
</body></html>
