<?php
// GA46: web upload where the administrator's browser makes the WebP derivatives.
// The server only reads file headers (no full decode), so it fits a 512 MiB host.
require_once __DIR__.'/admin.php';
require_once __DIR__.'/import.php';

const GALLERY_UPLOAD_MAX_BYTES = 33554432;   // 32 MB per file
const GALLERY_UPLOAD_MAX_PIXELS = 40000000;  // same limit as the Pillow worker
const GALLERY_RECEIVING_LIMIT = 900;         // seconds; matches the worker's 15 minute receive timeout

// Same result as Python uuid.uuid5(UUID(album_id), sha256) used by process_photo.py.
function gallery_uuid5(string $namespace, string $name): string {
    $hash=sha1(hex2bin(str_replace('-','',$namespace)).$name);
    $hex=substr($hash,0,12).'5'.substr($hash,13,3).dechex((hexdec($hash[16])&3)|8).substr($hash,17,15);
    return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20,12);
}

function gallery_uploaded(string $field): array {
    $file=$_FILES[$field]??null;
    if(!is_array($file)||($file['error']??-1)!==UPLOAD_ERR_OK||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name']))
        throw new AppException('GALLERY_INPUT','照片或預覽檔未完整送達，請重新上傳（每個檔最多32 MB）');
    $size=filesize($file['tmp_name']);
    if($size<1||$size>GALLERY_UPLOAD_MAX_BYTES)throw new AppException('GALLERY_INPUT','每張照片最多32 MB');
    return ['path'=>$file['tmp_name'],'size'=>$size,'name'=>$file['name']??''];
}

// A still WebP with only image chunks (no EXIF/XMP/ICC/animation); returns [width,height].
function gallery_webp_size(string $path): array {
    $handle=fopen($path,'rb');
    try{
        $head=fread($handle,12);$total=filesize($path);
        if(strlen($head)!==12||substr($head,0,4)!=='RIFF'||substr($head,8,4)!=='WEBP'||unpack('V',substr($head,4,4))[1]+8!==$total)throw new AppException('GALLERY_INPUT','預覽檔格式不正確');
        $offset=12;$image=false;
        while($offset<$total){
            fseek($handle,$offset);$chunk=fread($handle,8);if(strlen($chunk)!==8)throw new AppException('GALLERY_INPUT','預覽檔格式不正確');
            $type=substr($chunk,0,4);$length=unpack('V',substr($chunk,4,4))[1];
            if(!in_array($type,['VP8 ','VP8L','VP8X','ALPH'],true))throw new AppException('GALLERY_INPUT','預覽檔不可含拍攝資訊或動畫');
            if($type==='VP8X'){$flags=ord(fread($handle,1));if($flags&0x2E)throw new AppException('GALLERY_INPUT','預覽檔不可含拍攝資訊或動畫');}
            if($type==='VP8 '||$type==='VP8L')$image=true;
            $offset+=8+$length+($length&1);
        }
        if($offset!==$total||!$image)throw new AppException('GALLERY_INPUT','預覽檔格式不正確');
    }finally{fclose($handle);}
    $info=@getimagesize($path);
    if(!$info||($info['mime']??'')!=='image/webp'||$info[0]<1||$info[1]<1)throw new AppException('GALLERY_INPUT','預覽檔格式不正確');
    return [(int)$info[0],(int)$info[1]];
}

// The browser scales with its own rounding; allow one pixel on the short edge.
function gallery_scaled_ok(array $size,int $width,int $height,int $edge): bool {
    $scale=min(1,$edge/max($width,$height));$expected=[max(1,(int)round($width*$scale)),max(1,(int)round($height*$scale))];
    return max($size)===max($expected)&&abs($size[0]-$expected[0])<=1&&abs($size[1]-$expected[1])<=1;
}

function gallery_direct_upload(): array {
    $writer=new GalleryR2(gallery_writer_config());$db=getDB();$wid=currentWeddingId();$aid=gallery_id($_POST['album_id']??'');
    $files=[];foreach(['photo','preview','medium','thumbnail'] as $field)$files[$field]=gallery_uploaded($field);
    $original=$files['photo'];
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($original['path']);$ext=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??null;
    $dimensions=@getimagesize($original['path']);
    if(!$ext||!$dimensions||$dimensions[0]*$dimensions[1]>GALLERY_UPLOAD_MAX_PIXELS)throw new AppException('GALLERY_INPUT','僅接受32 MB、4,000萬像素以內的JPG、PNG或WebP照片');
    [$storedWidth,$storedHeight]=[(int)$dimensions[0],(int)$dimensions[1]];
    $sizes=[];foreach(['preview','medium','thumbnail'] as $kind)$sizes[$kind]=gallery_webp_size($files[$kind]['path']);
    // The preview is the full-size, upright photo: the stored size, or swapped when EXIF rotates it.
    $preview=$sizes['preview'];
    if($preview!==[$storedWidth,$storedHeight]&&$preview!==[$storedHeight,$storedWidth])throw new AppException('GALLERY_INPUT','預覽尺寸與原圖不符，請重新上傳');
    [$width,$height]=$preview;
    if(!gallery_scaled_ok($sizes['medium'],$width,$height,GALLERY_MEDIUM_EDGE)||!gallery_scaled_ok($sizes['thumbnail'],$width,$height,400))throw new AppException('GALLERY_INPUT','縮圖尺寸與原圖不符，請重新上傳');
    $name=gallery_text($original['name'],255);$sha=hash_file('sha256',$original['path']);
    $photoId=gallery_uuid5($aid,$sha);$profile=GALLERY_PROFILE;
    $keys=['original'=>"family-gallery/original/$aid/$photoId.$ext",'thumbnail'=>"family-gallery/thumbnail/$aid/$photoId-$profile.webp",
        'preview'=>"family-gallery/preview/$aid/$photoId-$profile.webp",'medium'=>gallery_medium_key($aid,$photoId)];
    $row=['version'=>1,'profile'=>$profile,'wedding_id'=>$wid,'album_id'=>$aid,'photo_id'=>$photoId,'original_name'=>$name,'sha256'=>$sha,'mime_type'=>$mime,
        'width'=>$width,'height'=>$height,'preview_width'=>$width,'preview_height'=>$height,
        'thumbnail_width'=>$sizes['thumbnail'][0],'thumbnail_height'=>$sizes['thumbnail'][1],'medium_width'=>$sizes['medium'][0],'medium_height'=>$sizes['medium'][1],'files'=>[]];
    foreach(['original'=>'photo','preview'=>'preview','medium'=>'medium','thumbnail'=>'thumbnail'] as $kind=>$field){
        $file=$files[$field];$row['files'][$kind]=['key'=>$keys[$kind],'size'=>$file['size'],'sha256'=>$kind==='original'?$sha:hash_file('sha256',$file['path']),'mime'=>$kind==='original'?$mime:'image/webp','path'=>$file['path']];
    }
    $db->beginTransaction();$jobId=null;
    try{
        gallery_admin_lock($db);$album=gallery_album_row($aid,$wid,true);if($album['status']==='deleting')throw new AppException('GALLERY_INPUT','相簿正在刪除');
        $query=$db->prepare('SELECT id FROM gallery_photos WHERE album_id=? AND sha256=?');$query->execute([$aid,$sha]);$existing=$query->fetchColumn();
        if($existing){$db->commit();return ['duplicate'=>true,'photo_id'=>$existing];}
        // One sender per photo at a time, so replacing a leftover object below cannot race another upload.
        $query=$db->prepare("SELECT COUNT(*) FROM gallery_jobs WHERE album_id=? AND kind='upload' AND status='receiving' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.sha256'))=? AND updated_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL ".GALLERY_RECEIVING_LIMIT." SECOND)");
        $query->execute([$aid,$sha]);if((int)$query->fetchColumn()>0)throw new AppException('GALLERY_INPUT','同一張照片正在上傳中，請稍後再試');
        $query=$db->prepare("SELECT COUNT(*) FROM gallery_jobs WHERE wedding_id=? AND kind='upload' AND status IN ('receiving','queued','running')");$query->execute([$wid]);if((int)$query->fetchColumn()>=50)throw new AppException('GALLERY_INPUT','目前有50張照片等待處理，請稍後再繼續上傳');
        $jobId=gallery_new_id();
        // Receipt before the external writes (no 'incoming' key: the worker never picks up a 'receiving' job).
        $payload=['direct'=>true,'sha256'=>$sha,'size'=>$original['size'],'mime'=>$mime,'original_name'=>$name,'outputs'=>array_map(fn($f)=>array_diff_key($f,['path'=>true]),$row['files'])];
        $db->prepare("INSERT INTO gallery_jobs(id,wedding_id,album_id,kind,payload,status,created_by) VALUES(?,?,?,'upload',?,'receiving',?)")->execute([$jobId,$wid,$aid,json_encode($payload,JSON_UNESCAPED_UNICODE),currentUser()['id']]);
        $db->commit();
        session_write_close();
        foreach($row['files'] as $kind=>$file)$writer->putFile($file['key'],$file['path'],$file['mime'],$file['sha256'],$kind==='original',$kind!=='original');
        $sequence=$db->prepare('SELECT GREATEST(COALESCE(MAX(sort_order),0),0)+10 FROM gallery_photos WHERE album_id=?');$sequence->execute([$aid]);$row['sort_order']=min(2147483647,(int)$sequence->fetchColumn());
        $row['album_title']=$album['title'];
        // GA51: shooting date from the original's EXIF (JPEG), else today's date; used in the photo name.
        $head=$mime==='image/jpeg'?(string)file_get_contents($original['path'],false,null,0,GALLERY_NAME_HEAD_BYTES):'';$row+=gallery_name_fields($head);
        gallery_import($db,[$row],[$writer,'verify'],true,function(PDO $db)use($aid,$wid){gallery_admin_lock($db);$album=gallery_album_row($aid,$wid,true);if($album['status']==='deleting')throw new AppException('GALLERY_INPUT','相簿正在刪除');});
        $db->prepare("UPDATE gallery_jobs SET status='done',result_photo_id=? WHERE id=? AND status='receiving'")->execute([$photoId,$jobId]);
        return ['duplicate'=>false,'photo_id'=>$photoId];
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        if($jobId)$db->prepare("UPDATE gallery_jobs SET status='failed',last_error='UPLOAD_RECEIVE_FAILED' WHERE id=? AND status='receiving'")->execute([$jobId]);
        throw $e;
    }
}
