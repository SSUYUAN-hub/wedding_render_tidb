<?php
require dirname(__DIR__,2).'/includes/gallery/auth.php';
gallery_api(function(){
    if($_SERVER['REQUEST_METHOD']!=='GET')gallery_json('請使用GET',405);$member=gallery_member();
    $query=getDB()->prepare("SELECT * FROM gallery_photos WHERE id=? AND status='ready'");$query->execute([gallery_id($_GET['id']??'')]);$row=$query->fetch();if(!$row)throw new AppException('GALLERY_DENIED','找不到照片');
    $album=gallery_allowed_album($row['album_id'],$member);gallery_json(['id'=>$row['id'],'src'=>gallery_storage()->signedRead($row['preview_key'],300),'thumbnail'=>gallery_storage()->signedRead($row['thumbnail_key'],300),'medium'=>!empty($row['medium_key'])?gallery_storage()->signedRead($row['medium_key'],300):null,'medium_width'=>(int)($row['medium_width']??0),'medium_height'=>(int)($row['medium_height']??0),'width'=>(int)$row['preview_width'],'height'=>(int)$row['preview_height'],'name'=>$row['original_name'],'can_download'=>(bool)$album['can_download']]);
});
