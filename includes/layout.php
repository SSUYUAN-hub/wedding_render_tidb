<?php
// 呼叫前須先設定 $pageTitle
require_once __DIR__ . '/wedding_info.php';
$user = currentUser();
$weddingId = currentWeddingId();
$db = getDB();
$wedding = $db->prepare("SELECT * FROM weddings WHERE id = ?");
$wedding->execute([$weddingId]);
$wedding = $wedding->fetch();

$pendingCount = 0;
if (hasPermission('account')) {
    $pendingCount = (int)$db->query("SELECT COUNT(*) FROM users WHERE status = 'pending'")->fetchColumn();
}

// 已報到但尚未分配座位的賓客數量，只有座位安排權限的人才需要知道
$needSeatCount = 0;
if (hasPermission('seats')) {
    $needSeatCount = (int)$db->query("SELECT COUNT(*) FROM guests WHERE checked_in = 1 AND table_id IS NULL AND (headcount - head_table_count) > 0")->fetchColumn();
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars(($pageTitle ?? '婚禮管理') . '｜' . wedding_site_title($wedding ?: []), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@2.44.0/tabler-icons.min.css">
<link rel="stylesheet" href="/wedding/assets/css/main.css?v=<?= @filemtime(__DIR__ . '/../assets/css/main.css') ?: time() ?>">
<link rel="manifest" href="/wedding/manifest.json">
<link rel="apple-touch-icon" href="/wedding/assets/icons/icon-180.png">
<meta name="theme-color" content="#9C7F52">
<script src="/wedding/assets/js/table-detail.js?v=<?= @filemtime(__DIR__ . '/../assets/js/table-detail.js') ?: time() ?>"></script>
</head>
<body>
<button class="mobile-menu-btn" id="mobileMenuBtn" onclick="toggleSidebar()"><i class="ti ti-menu-2"></i></button>
<div class="sidebar-backdrop" id="sidebarBackdrop" onclick="closeSidebar()"></div>
<script>
function toggleSidebar(){
  document.getElementById('sidebar').classList.toggle('mobile-open');
  document.getElementById('sidebarBackdrop').classList.toggle('show');
  document.getElementById('mobileMenuBtn').classList.toggle('hidden');
}
function closeSidebar(){
  document.getElementById('sidebar').classList.remove('mobile-open');
  document.getElementById('sidebarBackdrop').classList.remove('show');
  document.getElementById('mobileMenuBtn').classList.remove('hidden');
}
</script>
<div class="app">
  <aside class="sidebar" id="sidebar">
    <button class="sidebar-close-btn" onclick="closeSidebar()"><i class="ti ti-x"></i></button>
    <div class="sidebar-logo">
      <span class="sidebar-couple"><?= htmlspecialchars($wedding['groom'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> &amp; <?= htmlspecialchars($wedding['bride'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
      <span class="sidebar-wedding-title"><?= htmlspecialchars(wedding_site_title($wedding ?: []), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
      <small>婚禮管理系統</small>
    </div>
    <?php
    $nav = [
      ['guests',  'ti-users',       '賓客管理',  '/wedding/pages/guests.php'],
      ['rsvp',    'ti-mail',        'RSVP 邀請', '/wedding/pages/rsvp.php'],
      ['seats',   'ti-layout-grid', '座位安排',  '/wedding/pages/seats.php'],
      ['checkin', 'ti-scan',        '現場報到',  '/wedding/pages/checkin.php'],
      ['gift',    'ti-gift',        '禮金登記',  '/wedding/pages/gift.php'],
      ['budget',  'ti-chart-pie',   '預算追蹤',  '/wedding/pages/budget.php'],
      ['wedding', 'ti-heart',       '婚禮資料',  '/wedding/pages/wedding.php'],
      ['account', 'ti-users-group', '帳號管理',  '/wedding/pages/account.php'],
    ];
    $current = basename($_SERVER['PHP_SELF'], '.php');
    foreach ($nav as [$key, $icon, $label, $href]):
      // W1：婚禮資料不是功能權限，只看是否為最高權限
      if ($key === 'wedding' ? !isAdmin() : !hasPermission($key)) continue;
      $active = ($current === $key || ($key === 'seats' && $current === 'seat_queue') || ($key === 'guests' && $current === 'guests_import')) ? ' active' : '';
    ?>
    <a class="nav-item<?= $active ?>" href="<?= $href ?>">
      <i class="ti <?= $icon ?>"></i> <?= $label ?>
      <?php if ($key === 'account' && $pendingCount > 0): ?><span class="nav-dot" title="有 <?= $pendingCount ?> 筆待審核"></span><?php endif; ?>
      <?php if ($key === 'seats' && $needSeatCount > 0): ?><span class="nav-dot" title="有 <?= $needSeatCount ?> 位賓客已報到但尚未分配座位"></span><?php endif; ?>
    </a>
    <?php endforeach; ?>
    <div style="flex:1"></div>
    <div class="nav-item" style="border-top:0.5px solid #E6DCC8;margin-top:8px">
      <i class="ti ti-user"></i> <?= htmlspecialchars($user['name']) ?>
      <a href="/wedding/password.php" style="margin-left:auto;color:#8A7D6A;font-size:12px">修改密碼</a>
      <a href="/wedding/logout.php" style="margin-left:8px;color:#B23A22;font-size:12px">登出</a>
    </div>
  </aside>
  <div class="main">
    <div class="modal-overlay" id="modal-row-detail">
      <div class="modal">
        <h3 id="row-detail-title">詳細資料</h3>
        <div id="row-detail-body"></div>
        <div class="modal-footer"><button class="btn" onclick="closeDetailModal()">關閉</button></div>
      </div>
    </div>
