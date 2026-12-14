<?php
if(PHP_SAPI!=='cli'||getenv('GA2_ISOLATED_TEST')!=='yes')exit(2);
require dirname(__DIR__).'/includes/gallery/web.php';
try{
    $rows=gallery_manifest('/sample/manifest.jsonl');$storage=gallery_storage();
    if(count($rows)!==20)throw new RuntimeException('unexpected fixture scope');
    foreach($rows as $row)foreach($row['files'] as $file)$storage->verify($file);
    echo "PASS original 20-photo / 60-object R2 fixture remains intact\n";
    foreach(['cloud-delete-check.json'=>'png','large-upload-check.json'=>'jpg'] as $receipt=>$extension){
        $deleted=json_decode(file_get_contents('/qa/'.$receipt),true,32,JSON_THROW_ON_ERROR);
        $aid=gallery_id($deleted['album_id']);$pid=gallery_id($deleted['photo_id']);
        if(in_array($aid,array_column($rows,'album_id'),true))throw new RuntimeException('unsafe deleted fixture scope');
        $keys=['family-gallery/original/'.$aid.'/'.$pid.'.'.$extension,'family-gallery/thumbnail/'.$aid.'/'.$pid.'-'.GALLERY_PROFILE.'.webp','family-gallery/preview/'.$aid.'/'.$pid.'-'.GALLERY_PROFILE.'.webp','family-gallery/incoming/'.gallery_id($deleted['upload_job_id']).'.'.$extension];
        foreach($keys as $key){
            $missing=false;
            try{$storage->verify(['key'=>$key,'size'=>1,'mime'=>'image/png','sha256'=>str_repeat('0',64)]);}catch(Aws\S3\Exception\S3Exception $e){$missing=$e->getStatusCode()===404;}
            if(!$missing)throw new RuntimeException('deleted test object remains');
        }
    }
    echo "PASS synthetic and full-resolution test originals, thumbnails, previews and incoming objects are all absent after deletion\n";
}catch(Throwable $e){fwrite(STDERR,'GA2 integrity failed ('.get_class($e)."); sensitive values suppressed\n");exit(1);}
