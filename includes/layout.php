<?php
// 呼叫前須先設定 $pageTitle
require_once __DIR__ . '/wedding_info.php';
$user = currentUser();
$weddingId = currentWeddingId();
$db = getDB();
require_once __DIR__ . '/sidebar_identity.php';
$identityStmt = $db->prepare('SELECT u.title, g.name AS group_name FROM users u LEFT JOIN `groups` g ON g.id=u.group_id WHERE u.id=?');
$identityStmt->execute([$user['id']]);
$identityRow = $identityStmt->fetch() ?: [];
$identityTitle = trim((string)($identityRow['title'] ?? ''));
[$identityImage, $identityEffect, $identityIcon] = sidebar_identity($identityTitle, (string)($identityRow['group_name'] ?? ''));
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
<link rel="stylesheet" href="/wedding/assets/css/admin-profile.css?v=<?= filemtime(__DIR__ . '/../assets/css/admin-profile.css') ?>">
<link rel="stylesheet" href="/wedding/assets/css/role-refinements.css?v=<?= filemtime(__DIR__ . '/../assets/css/role-refinements.css') ?>">
<?php foreach (($pageStyles ?? []) as $style): ?>
<link rel="stylesheet" href="/wedding/assets/css/<?= htmlspecialchars($style, ENT_QUOTES, 'UTF-8') ?>?v=<?= filemtime(__DIR__ . '/../assets/css/' . $style) ?>">
<?php endforeach; ?>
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
    <nav class="sidebar-navigation" aria-label="功能導覽">
    <?php
    $nav = [
      ['guests',  'ti-users',       '賓客管理',  '/wedding/pages/guests.php'],
      ['rsvp',    'ti-mail',        'RSVP 邀請', '/wedding/pages/rsvp.php'],
      ['seats',   'ti-layout-grid', '座位安排',  '/wedding/pages/seats.php'],
      ['checkin', 'ti-scan',        '現場報到',  '/wedding/pages/checkin.php'],
      ['gift',    'ti-gift',        '禮金登記',  '/wedding/pages/gift.php'],
      ['cakes',   'ti-package',     '喜餅管理',  '/wedding/pages/cakes.php'],
      ['budget',  'ti-chart-pie',   '預算追蹤',  '/wedding/pages/budget.php'],
      ['wedding', 'ti-heart',       '婚禮資料',  '/wedding/pages/wedding.php'],
      ['account', 'ti-users-group', '帳號管理',  '/wedding/pages/account.php'],
    ];
    if (env_bool('GALLERY_ENABLED', false)) $nav[] = ['gallery', 'ti-photo', '家庭相簿', '/wedding/pages/gallery.php'];
    $current = basename($_SERVER['PHP_SELF'], '.php');
    foreach ($nav as [$key, $icon, $label, $href]):
      // W1：婚禮資料不是功能權限，只看是否為最高權限
      if (in_array($key, ['wedding', 'gallery'], true) ? !isAdmin() : !hasPermission($key)) continue;
      $active = ($current === $key || ($key === 'seats' && $current === 'seat_queue') || ($key === 'guests' && $current === 'guests_import')) ? ' active' : '';
    ?>
    <a class="nav-item<?= $active ?>" href="<?= $href ?>">
      <i class="ti <?= $icon ?>"></i> <?= $label ?>
      <?php if ($key === 'account' && $pendingCount > 0): ?><span class="nav-dot" title="有 <?= $pendingCount ?> 筆待審核"></span><?php endif; ?>
      <?php if ($key === 'seats' && $needSeatCount > 0): ?><span class="nav-dot" title="有 <?= $needSeatCount ?> 位賓客已報到但尚未分配座位"></span><?php endif; ?>
    </a>
    <?php endforeach; ?>
    </nav>
    <div class="sidebar-footer">
    <a class="sidebar-home" href="/wedding/index.php"><i class="ti ti-home" aria-hidden="true"></i>婚禮首頁<i class="ti ti-arrow-up-right" aria-hidden="true"></i></a>
    <div class="sidebar-account"><section class="rit-profile <?= in_array($identityImage, ['groom', 'bride', 'admin'], true) ? 'role-refined' : '' ?>">
      <img class="rit-avatar" src="/wedding/assets/images/roles/<?= $identityImage ?>.webp" alt="">
      <div class="rit-copy"><div class="rit-name"><?= htmlspecialchars($user['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
        <span class="rit-title <?= $identityEffect ?>">
          <?php if (in_array($identityImage, ['groom', 'bride'], true)): ?>
            <span class="bb-plume bb-plume-left" aria-hidden="true"></span><span class="bb-plume bb-plume-right" aria-hidden="true"></span>
            <span class="bb-crest" aria-hidden="true"><i class="ti <?= $identityImage === 'groom' ? 'ti-star' : 'ti-diamond' ?>"></i></span>
            <span class="bb-crest-star bb-crest-star-a" aria-hidden="true">✦</span><span class="bb-crest-star bb-crest-star-b" aria-hidden="true">✧</span>
          <?php elseif ($identityImage === 'admin'): ?>
            <span class="ig-rays" aria-hidden="true"><?php
              $identitySparks = [
                [-42,-9,-64,-23,'#97dff1','-.2s'],[-13,-12,-20,-29,'#bbabff','-1.6s'],
                [35,-11,58,-25,'#f2abd9','-2.9s'],[44,0,73,1,'#f5d49b','-.9s'],
                [32,10,56,26,'#a8ebdc','-2.1s'],[-17,12,-27,29,'#b8c0ff','-3.3s'],[-44,2,-72,4,'#92d9f2','-2.5s'],
              ];
              foreach ($identitySparks as [$sx,$sy,$x,$y,$color,$delay]): ?>
                <span class="ig-ray" style="--spark-start-x:<?= $sx ?>px;--spark-start-y:<?= $sy ?>px;--spark-x:<?= $x ?>px;--spark-y:<?= $y ?>px;--spark-color:<?= $color ?>;--spark-delay:<?= $delay ?>"></span>
              <?php endforeach; ?></span>
            <span class="ig-rivet ig-rivet-left" aria-hidden="true"></span><span class="ig-rivet ig-rivet-right" aria-hidden="true"></span>
          <?php elseif ($identityIcon !== ''): ?>
            <span class="rit-emblem" aria-hidden="true"><i class="ti <?= $identityIcon ?>"></i></span>
          <?php endif; ?>
          <span class="rit-title-text"><?= htmlspecialchars($identityTitle !== '' ? $identityTitle : '未設定職稱', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
        </span>
      </div>
      <details><summary aria-label="帳號選單">⋯</summary><div class="rit-menu"><a href="/wedding/password.php">修改密碼</a><a href="/wedding/logout.php">登出</a></div></details>
    </section></div>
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
