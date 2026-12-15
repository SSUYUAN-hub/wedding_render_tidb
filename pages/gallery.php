<?php
require dirname(__DIR__).'/includes/gallery/admin.php';gallery_enabled();requireLogin();requireAdmin();
$pageTitle='家庭相簿';$pageStyles=['gallery.css'];require dirname(__DIR__).'/includes/layout.php';
?>
<link rel="stylesheet" href="/wedding/assets/vendor/photoswipe/photoswipe.css">
<div class="topbar"><h2>家庭相簿管理</h2><div class="topbar-actions"><a class="btn" href="/wedding/gallery/" target="_blank" rel="noreferrer">開啟家庭瀏覽入口 ↗</a></div></div>
<main class="content gallery-admin" id="gallery-admin" data-csrf="<?=gallery_escape(csrfToken())?>">
  <div class="ga-shell">
    <nav class="gallery-tabs" role="tablist" aria-label="相簿管理功能">
      <button class="ga-tab" role="tab" data-tab="albums" aria-selected="true">相簿與照片</button>
      <button class="ga-tab" role="tab" data-tab="members" aria-selected="false">家庭成員與權限</button>
      <button class="ga-tab" role="tab" data-tab="jobs" aria-selected="false">上傳與刪除進度</button>
      <button class="ga-tab" role="tab" data-tab="logs" aria-selected="false">下載授權紀錄</button>
    </nav>
    <p id="gallery-admin-message" role="status" aria-live="polite"></p>
    <section id="gallery-admin-screen"></section>
  </div>
  <dialog id="gallery-photo-dialog" class="ga-photo-dialog" aria-labelledby="gallery-photo-dialog-title"></dialog>
  <dialog id="gallery-admin-confirm" aria-labelledby="gallery-confirm-title" aria-describedby="gallery-confirm-description"><form method="dialog"><div class="ga-confirm-body"><span class="ga-confirm-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-12M9 7V4h6v3"/></svg></span><div class="ga-confirm-copy"><h2 id="gallery-confirm-title">確認刪除</h2><p id="gallery-confirm-description"></p><p class="gallery-muted">雲端原圖、預覽與縮圖將被清理，無法復原。你電腦中的原始照片不受影響。</p></div></div><div class="gallery-actions"><button class="gallery-button" value="cancel">取消</button><button type="button" class="gallery-button gallery-danger" id="gallery-confirm-yes">確認刪除</button></div></form></dialog>
</main>
</div></div><script type="module" src="/wedding/assets/js/gallery-admin.js"></script></body></html>
