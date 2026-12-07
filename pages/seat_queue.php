<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermission('seats');
$pageTitle = '待分配座位';
require_once __DIR__ . '/../includes/layout.php';
?>

<div class="topbar">
  <h2>待分配座位</h2>
</div>

<div class="content">
  <a href="/wedding/pages/seats.php" class="backlink"><i class="ti ti-arrow-left"></i> 返回座位安排</a>
  <div id="queue-list"></div>
</div>

<script>
const CSRF = <?= json_encode(csrfToken()) ?>;
const CAN_SEAT_EDIT = <?= json_encode(hasSeatEditPermission()) ?>; // G37：只能查看時不顯示指派按鈕
function esc(s){ return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

async function loadQueue() {
  const res  = await fetch('/wedding/api/seats.php?need_seat=1');
  const data = await res.json();
  const list = document.getElementById('queue-list');
  if (!data.ok) return;

  if (!data.data.length) {
    list.innerHTML = '<div class="card" style="padding:28px;text-align:center;color:#8A7D6A;font-size:13px">目前沒有賓客在等待分配座位</div>';
    return;
  }

  list.innerHTML = '<div class="card">' + data.data.map(function(g){
    return `<div class="need-item">
      <div>
        <div class="seat-needed-name">${esc(g.name)}</div>
        <div class="need-tags">
          <span class="tag tag-relation">${esc(g.relation || '關係未填寫')}</span>
          <span class="tag tag-count">${g.headcount} 人</span>
          ${parseInt(g.head_table_count) > 0 ? `<span class="tag tag-relation"><i class="ti ti-crown"></i> 另${g.head_table_count}人在主桌</span>` : ''}
          ${g.baby_seat == '1' ? `<span class="tag tag-baby"><i class="ti ti-baby-carriage"></i> 嬰兒座椅 ${parseInt(g.baby_seat_count) || 1} 張</span>` : ''}
        </div>
        <div class="seat-needed-time">${esc(g.checked_in_at || '')} 報到</div>
        ${g.note ? `<div class="need-note"><i class="ti ti-note"></i> ${esc(g.note)}</div>` : ''}
      </div>
      ${CAN_SEAT_EDIT ? `<button class="btn btn-sm btn-primary" onclick="goAssign(${g.id})"><i class="ti ti-user-plus"></i> 指派座位</button>` : ''}
    </div>`;
  }).join('') + '</div>';
}

function goAssign(id) {
  location.href = '/wedding/pages/seats.php?assign_guest=' + id + '&from=queue';
}

loadQueue();
</script>
</div></div>
</body></html>
