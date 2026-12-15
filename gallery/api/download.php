<?php
require dirname(__DIR__,2).'/includes/gallery/auth.php';
gallery_api(function(){
    gallery_session();gallery_post();$input=gallery_input();
    if(($input['accepted']??false)!==true||($input['terms_version']??'')!==GALLERY_TERMS_VERSION)throw new AppException('GALLERY_INPUT','請確認目前版本的私人使用範圍');
    $db=getDB();$db->beginTransaction();
    try{
        $member=gallery_member(true);$query=$db->prepare("SELECT * FROM gallery_photos WHERE id=? AND status='ready' FOR UPDATE");$query->execute([gallery_id($input['photo_id']??'')]);$photo=$query->fetch();if(!$photo)throw new AppException('GALLERY_DENIED','找不到可下載的照片');
        $album=gallery_allowed_album($photo['album_id'],$member,true,true);
        $url=gallery_storage()->signedRead($photo['original_key'],300,gallery_photo_name($photo,$album['code']));
        $db->prepare("INSERT INTO gallery_download_logs(id,member_id,album_id,resource_type,resource_id,terms_version,accepted_at,issued_at,expires_at) VALUES(?,?,?,'photo',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 300 SECOND))")->execute([gallery_new_id(),$member['id'],$photo['album_id'],$photo['id'],GALLERY_TERMS_VERSION]);
        $db->commit();gallery_json(['url'=>$url,'expires_in'=>300]);
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
});
