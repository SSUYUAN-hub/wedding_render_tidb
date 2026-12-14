<?php
require dirname(__DIR__).'/includes/gallery/admin.php';gallery_enabled();requireLogin();requireAdmin();
$pageTitle='家庭相簿';$pageStyles=['gallery.css'];require dirname(__DIR__).'/includes/layout.php';
?>
<link rel="stylesheet" href="/wedding/assets/vendor/photoswipe/photoswipe.css">
<div class="topbar"><h2>家庭相簿管理</h2></div>
<main class="content gallery-admin" id="gallery-admin" data-csrf="<?=gallery_escape(csrfToken())?>">
  <div class="gallery-tabs" role="tablist" aria-label="相簿管理功能">
    <button class="gallery-button" role="tab" data-tab="albums" aria-selected="true">相簿與照片</button>
    <button class="gallery-button" role="tab" data-tab="members" aria-selected="false">家庭成員與權限</button>
    <button class="gallery-button" role="tab" data-tab="jobs" aria-selected="false">上傳與刪除進度</button>
    <button class="gallery-button" role="tab" data-tab="logs" aria-selected="false">下載授權紀錄</button>
  </div>
  <p id="gallery-admin-message" role="status" aria-live="polite"></p>
  <section id="gallery-admin-screen"></section>
  <dialog id="gallery-admin-confirm"><form method="dialog"><h2 id="gallery-confirm-title">確認刪除</h2><p id="gallery-confirm-description"></p><p class="gallery-muted">雲端原圖、預覽與縮圖將被清理。你電腦中的原始照片不受影響。</p><div class="gallery-actions"><button class="gallery-button" value="cancel">取消</button><button type="button" class="gallery-button gallery-danger" id="gallery-confirm-yes">確認刪除</button></div></form></dialog>
</main>
</div></div><script type="module" src="/wedding/assets/js/gallery-admin.js"></script></body></html>
