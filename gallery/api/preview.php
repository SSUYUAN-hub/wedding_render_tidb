<?php
require dirname(__DIR__,2).'/includes/gallery/auth.php';
function gallery_preview_item(array $row,array $album): array {
    $storage=gallery_storage();
    return ['id'=>$row['id'],'src'=>$storage->signedRead($row['preview_key'],300),'thumbnail'=>$storage->signedRead($row['thumbnail_key'],300),'medium'=>!empty($row['medium_key'])?$storage->signedRead($row['medium_key'],300):null,'medium_width'=>(int)($row['medium_width']??0),'medium_height'=>(int)($row['medium_height']??0),'width'=>(int)$row['preview_width'],'height'=>(int)$row['preview_height'],'name'=>gallery_photo_name($row,$album['code']),'can_download'=>(bool)$album['can_download']];
}
gallery_api(function(){
    if($_SERVER['REQUEST_METHOD']!=='GET')gallery_json('請使用GET',405);$member=gallery_member();
    // GA50: ?ids=a,b,c (up to 60, one album) signs a whole batch in one request, so a phone scrolling a large album
    // sends about 1/60 of the requests it used to. Photos that are not viewable are simply left out.
    if(isset($_GET['ids'])){
        $ids=array_values(array_unique(array_filter(explode(',',(string)$_GET['ids']),'strlen')));
        if(!$ids||count($ids)>60)throw new AppException('GALLERY_INPUT','照片代碼數量不正確');
        $ids=array_map('gallery_id',$ids);
        $query=getDB()->prepare("SELECT * FROM gallery_photos WHERE id IN (".implode(',',array_fill(0,count($ids),'?')).") AND status='ready'");$query->execute($ids);
        $rows=$query->fetchAll();$albums=[];$photos=[];
        foreach($rows as $row){
            if(!array_key_exists($row['album_id'],$albums)){try{$albums[$row['album_id']]=gallery_allowed_album($row['album_id'],$member);}catch(AppException $e){$albums[$row['album_id']]=null;}}
            if($albums[$row['album_id']])$photos[]=gallery_preview_item($row,$albums[$row['album_id']]);
        }
        gallery_json(['photos'=>$photos]);
    }
    $query=getDB()->prepare("SELECT * FROM gallery_photos WHERE id=? AND status='ready'");$query->execute([gallery_id($_GET['id']??'')]);$row=$query->fetch();if(!$row)throw new AppException('GALLERY_DENIED','找不到照片');
    $album=gallery_allowed_album($row['album_id'],$member);gallery_json(gallery_preview_item($row,$album));
});
