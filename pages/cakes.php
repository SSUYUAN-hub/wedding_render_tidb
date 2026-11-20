<?php
require_once __DIR__.'/../includes/auth.php';
requireLogin();if(!(isAdmin()||hasPermission('cakes')))denyAccess();
$pageTitle='喜餅管理';$pageStyles=['admin-lists.css','cakes.css'];
require_once __DIR__.'/../includes/layout.php';
?>
<div class="topbar admin-topbar"><h2>喜餅管理</h2><div class="cake-top-actions"><?php if(hasEditPermission()): ?><button class="btn btn-primary cake-desktop-only" type="button" data-cake-extra-add>＋ 手動加入</button><?php endif; ?><button class="btn" type="button" data-cake-rules>關係預設盒數</button><button class="btn cake-desktop-only" type="button" data-cake-export>輸出總表</button><details class="admin-tools"><summary class="btn" aria-label="喜餅功能選單">⋯</summary><div class="admin-tools-menu">
<?php if(hasEditPermission()): ?><button type="button" class="cake-mobile-only" data-cake-extra-add>手動加入喜餅對象</button><button type="button" data-cake-stock>設定喜餅總數</button><?php endif; ?>
<button type="button" data-cake-stock-history>總數修改紀錄</button><button type="button" data-cake-rule-history>預設盒數修改紀錄</button><button type="button" class="cake-mobile-only" data-cake-export>輸出總表</button></div></details></div></div>
<div class="content cake-content" id="cake-root">
 <div class="cake-section-heading"><span>預計發放</span><?php if(hasEditPermission()): ?><button type="button" class="btn btn-sm" data-cake-stock>設定喜餅總數</button><?php endif; ?></div>
 <div class="cake-stats cake-plan-stats" id="cake-plan-stats"></div>
 <div class="cake-section-heading">實際發放</div><div class="cake-stats cake-actual-stats" id="cake-actual-stats"></div>
 <div class="cake-warning" id="cake-warning" role="status" hidden></div>
 <div class="cake-card"><div class="cake-toolbar"><input type="search" id="cake-search" placeholder="搜尋賓客姓名…" aria-label="搜尋賓客姓名"><button type="button" class="btn cake-mobile-only" data-cake-filter id="cake-filter-button">篩選</button></div>
 <div class="cake-filterbar cake-desktop-only" id="cake-filterbar"></div>
 <div class="cake-summary" id="cake-summary" hidden aria-live="polite"></div><div class="admin-inline-error" id="cake-error" role="alert"></div>
 <table class="cake-table"><thead><tr><th>姓名</th><th class="cake-relation">關係</th><th><span class="cake-desktop-label">設定發放</span><span class="cake-mobile-label">設定</span></th><th><span class="cake-desktop-label">實際領取</span><span class="cake-mobile-label">實領</span></th><th class="cake-note">喜餅備註</th><th>操作</th></tr></thead><tbody id="cake-rows"></tbody></table><div class="cake-footer" id="cake-footer"></div></div>
</div>
<dialog id="cake-dialog" class="admin-list-dialog cake-dialog" aria-labelledby="cake-dialog-title"><div class="cake-dialog-main"><h3 id="cake-dialog-title" tabindex="-1"></h3><div id="cake-dialog-body"></div><div id="cake-dialog-actions" class="admin-dialog-actions"></div></div><aside class="cake-drawer" id="cake-drawer" aria-label="領取紀錄" hidden><div class="cake-drawer-inner" id="cake-drawer-inner"></div></aside></dialog>
<script>const CSRF=<?=json_encode(csrfToken())?>;const CAKE_CAN_EDIT=<?=json_encode(hasEditPermission())?>;</script>
<script src="/wedding/assets/js/cakes.js?v=<?=filemtime(__DIR__.'/../assets/js/cakes.js')?>"></script><script>CakeUI.initManager();</script>
</div></div></body></html>
