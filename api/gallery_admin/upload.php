<?php
require dirname(__DIR__,2).'/includes/gallery/admin.php';
gallery_api(function(){
    gallery_admin();gallery_post();gallery_require_upload();$writer=new GalleryR2(gallery_writer_config());$db=getDB();$wid=currentWeddingId();
    $file=$_FILES['photo']??null;
    if(!is_array($file)||($file['error']??-1)!==UPLOAD_ERR_OK||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name']))throw new AppException('GALLERY_INPUT','請選擇可上傳的照片，每張最多32 MB');
    $size=filesize($file['tmp_name']);$mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);$ext=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??null;
    $dimensions=@getimagesize($file['tmp_name']);
    if(!$ext||!$dimensions||$size<1||$size>32*1024*1024||$dimensions[0]*$dimensions[1]>40000000)throw new AppException('GALLERY_INPUT','僅接受32 MB、4,000萬像素以內的JPG、PNG或WebP照片');
    $name=gallery_text($file['name']??null,255);$sha=hash_file('sha256',$file['tmp_name']);$aid=gallery_id($_POST['album_id']??'');
    $db->beginTransaction();$incoming=null;$jobId=null;
    try{
        gallery_admin_lock($db);$album=gallery_album_row($aid,$wid,true);if($album['status']==='deleting')throw new AppException('GALLERY_INPUT','相簿正在刪除');
        $query=$db->prepare('SELECT id FROM gallery_photos WHERE album_id=? AND sha256=?');$query->execute([$aid,$sha]);$existing=$query->fetchColumn();
        if($existing){$db->commit();gallery_json(['duplicate'=>true,'photo_id'=>$existing]);}
        $query=$db->prepare("SELECT COUNT(*) FROM gallery_jobs WHERE wedding_id=? AND kind='upload' AND status IN ('receiving','queued','running')");$query->execute([$wid]);if((int)$query->fetchColumn()>=50)throw new AppException('GALLERY_INPUT','目前有50張照片等待處理，請稍後再繼續上傳');
        $jobId=gallery_new_id();$incoming='family-gallery/incoming/'.$jobId.'.'.$ext;
        // Publish a recoverable receipt before the external write; a crash can be retried.
        $payload=['incoming'=>$incoming,'sha256'=>$sha,'size'=>$size,'mime'=>$mime,'original_name'=>$name];
        $db->prepare("INSERT INTO gallery_jobs(id,wedding_id,album_id,kind,payload,status,created_by) VALUES(?,?,?,'upload',?,'receiving',?)")->execute([$jobId,$wid,$aid,json_encode($payload,JSON_UNESCAPED_UNICODE),currentUser()['id']]);
        $db->commit();
        session_write_close();
        $writer->putFile($incoming,$file['tmp_name'],$mime,$sha,true);
        $db->prepare("UPDATE gallery_jobs SET status='queued' WHERE id=? AND status='receiving'")->execute([$jobId]);
        gallery_json(['job_id'=>$jobId,'duplicate'=>false],202);
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        if($jobId)$db->prepare("UPDATE gallery_jobs SET status='failed',last_error='UPLOAD_RECEIVE_FAILED' WHERE id=? AND status='receiving'")->execute([$jobId]);
        throw $e;
    }
});
