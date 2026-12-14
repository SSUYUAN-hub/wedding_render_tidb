<?php
// GA36 read-only diagnostic: latest ZIP jobs and source-size check. Prints no keys, URLs or secrets.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/includes/gallery/worker.php';
$db=getDB();
foreach($db->query("SELECT id,status,last_error,attempts,created_at,updated_at,payload FROM gallery_jobs WHERE kind='archive' ORDER BY created_at DESC LIMIT 3") as $j){
    $p=json_decode($j['payload'],true);
    echo json_encode(['job'=>substr($j['id'],0,8),'status'=>$j['status'],'error'=>$j['last_error'],'attempts'=>(int)$j['attempts'],'count'=>count($p['photo_ids']??[]),'progress'=>$p['progress']??null,'bytes'=>$p['bytes']??null,'upload_started'=>!empty($p['upload_id'])||!empty($p['key']),'created'=>$j['created_at'],'updated'=>$j['updated_at']],JSON_UNESCAPED_UNICODE),"\n";
    if(!empty($p['photo_ids'])){
        $writer=new GalleryR2(gallery_writer_config());
        foreach(array_slice($p['photo_ids'],0,2) as $i=>$id){
            $q=$db->prepare('SELECT original_key,file_size FROM gallery_photos WHERE id=?');$q->execute([$id]);$r=$q->fetch();
            try{$s=$writer->openRead($r['original_key']);$n=0;while(!$s->eof()){$n+=strlen((string)$s->read(1048576));}$s->close();
                echo "  photo#$i db_size={$r['file_size']} streamed_bytes=$n match=".($n===(int)$r['file_size']?'yes':'NO')."\n";}
            catch(Throwable $e){echo "  photo#$i stream_error=".get_class($e).($e instanceof Aws\S3\Exception\S3Exception?' http='.$e->getStatusCode().' code='.$e->getAwsErrorCode():'')."\n";}
        }
        try{$k='family-gallery/archives/'.gallery_new_id().'.zip';$u=$writer->archiveStart($k);$writer->archiveAbort($k,$u);echo "  multipart_start_abort=ok\n";}
        catch(Throwable $e){echo "  multipart_error=".get_class($e).($e instanceof Aws\S3\Exception\S3Exception?' http='.$e->getStatusCode().' code='.$e->getAwsErrorCode():'')."\n";}
        break;
    }
}
