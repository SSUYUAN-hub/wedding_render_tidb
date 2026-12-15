<?php
// GA35 family album page (accepted GA2W Google-style viewer). Included by gallery/index.php after gallery_member_page().
// GA36: original file sizes are included so the ZIP confirmation can show the size.
// Only photo metadata is embedded; images are authorized on demand through api/preview.php.
$albumId=is_string($_GET['album']??null)?$_GET['album']:'';
try{$album=gallery_allowed_album($albumId,$member);}
catch(AppException){
    http_response_code(404);
    ?><!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>找不到相簿</title><link rel="stylesheet" href="/wedding/assets/css/gallery-album.css?v=GA38"></head><body class="gallery-album-page"><main class="gp gp-missing"><h1>找不到可瀏覽的相簿</h1><p>相簿可能尚未開放，或你的帳號沒有瀏覽權限。</p><p><a href="/wedding/gallery/">返回所有相簿</a></p></main></body></html><?php
    exit;
}
$query=getDB()->prepare("SELECT id,original_name,photo_no,name_date,mime_type,preview_width,preview_height,file_size FROM gallery_photos WHERE album_id=? AND status='ready' ORDER BY sort_order,id");
$query->execute([$album['id']]);
$photos=[];
foreach($query->fetchAll() as $row){$photos[]=['id'=>$row['id'],'name'=>gallery_photo_name($row,$album['code']),'width'=>(int)$row['preview_width'],'height'=>(int)$row['preview_height'],'size'=>(int)$row['file_size']];}
$boot=json_encode(['album'=>['id'=>$album['id'],'title'=>$album['title'],'can_download'=>(int)$album['can_download']===1],'photos'=>$photos],
    JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR);
?><!doctype html>
<html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><meta name="gallery-csrf" content="<?=gallery_escape($_SESSION['csrf'])?>">
<title><?=gallery_escape($album['title'])?>・家庭相簿</title>
<link rel="stylesheet" href="/wedding/assets/vendor/photoswipe/photoswipe.css">
<link rel="stylesheet" href="/wedding/assets/css/gallery-album.css?v=GA54">
<script>/* GA39: a cross-page transition the browser aborts (other page not opted in, reduced motion) is harmless; keep it out of the error log. */for(const t of ["pageswap","pagereveal"])addEventListener(t,e=>{const v=e.viewTransition;if(v)for(const p of [v.ready,v.finished,v.updateCallbackDone])p&&p.catch(()=>{});});</script>
<noscript><style>#gp-review{opacity:1!important}.gallery-route-spinner{display:none}</style></noscript>
</head><body class="gallery-album-page">
<div class="gallery-route-spinner show" aria-hidden="true"><svg viewBox="0 0 48 48"><circle cx="24" cy="24" r="18"/></svg></div>
<div id="gp-review" class="gp"><noscript><p>請開啟瀏覽器的 JavaScript 以瀏覽相簿。<a href="/wedding/gallery/">返回所有相簿</a></p></noscript></div>
<script type="application/json" id="gallery-album-data"><?=$boot?></script>
<script src="/wedding/assets/js/gallery-album.js?v=GA54" defer></script>
</body></html>
