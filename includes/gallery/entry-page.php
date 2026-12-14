<?php
// Included only after the existing family-member authentication in gallery/index.php.
if (!isset($member)) { http_response_code(404); exit; }
// GA39: the album list is rendered from embedded data before the first paint (no loading text); no signed URLs in HTML.
$entryBoot=json_encode(['albums'=>gallery_member_albums($member,false)],JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR);
?>
<!doctype html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="gallery-csrf" content="<?=gallery_escape($_SESSION['csrf'])?>">
<title>家庭相簿｜我們的光影紀事</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,500;1,400&family=Great+Vibes&family=Noto+Serif+TC:wght@400;500&family=Noto+Sans+TC:wght@400;500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/wedding/assets/css/gallery-entry.css?v=GA39">
<link rel="expect" href="#gallery-entry-ready" blocking="render">
<script>/* GA39: a cross-page transition the browser aborts (other page not opted in, reduced motion) is harmless; keep it out of the error log. */for(const t of ["pageswap","pagereveal"])addEventListener(t,e=>{const v=e.viewTransition;if(v)for(const p of [v.ready,v.finished,v.updateCallbackDone])p&&p.catch(()=>{});});</script>
</head>
<body>
<div id="gallery-stage">
<div id="family-gallery-entry" class="entry chapters">
<header class="entry-header">
<a class="entry-brand" href="/wedding/"><span class="brand-symbol"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.2" aria-hidden="true"><path d="M12 20S3 14.5 3 8.5C3 3.5 9 2 12 6c3-4 9-2.5 9 2.5 0 6-9 11.5-9 11.5Z"/></svg></span><span><b>Our story</b><small>家庭相簿</small></span></a>
<nav class="entry-member-actions" aria-label="帳戶與網站導覽"><a class="home-link" href="/wedding/">婚禮首頁</a><span class="member-label"><?=gallery_escape($member['display_name'])?></span><form action="/wedding/gallery/logout.php" method="post"><input type="hidden" name="csrf" value="<?=gallery_escape($_SESSION['csrf'])?>"><button class="entry-logout" type="submit">登出</button></form></nav>
</header>
<main id="gallery-entry-content"><noscript><p class="entry-message">請開啟瀏覽器的 JavaScript，以瀏覽家庭相簿。</p></noscript></main>
<footer class="entry-footer"><span class="footer-script">With love, always.</span><p>屬於我們，也留給最親愛的你。</p><small>僅限受邀家庭成員瀏覽</small></footer>
</div>
</div>
<button id="gallery-entry-top" class="entry-back-top" type="button" aria-label="回到頁面最上方" hidden><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m6 11 6-6 6 6M12 5v14"/></svg><span>TOP</span></button>
<div class="gallery-route-spinner" aria-hidden="true"><svg viewBox="0 0 48 48"><circle cx="24" cy="24" r="18"/></svg></div>
<script type="application/json" id="gallery-entry-data"><?=$entryBoot?></script>
<script src="/wedding/assets/js/gallery-entry.js?v=GA39"></script>
<div id="gallery-entry-ready" hidden></div>
</body>
</html>
