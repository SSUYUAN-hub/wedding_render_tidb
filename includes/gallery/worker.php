<?php
require_once __DIR__.'/web.php';
require_once __DIR__.'/import.php';
require_once __DIR__.'/archive.php';
require_once __DIR__.'/auth.php'; // GA36: gallery_allowed_album() for member-scoped ZIP jobs
function gallery_claim_job(PDO $db): ?array {
    $db->prepare("UPDATE gallery_jobs SET status='failed',last_error='UPLOAD_RECEIVE_TIMEOUT' WHERE status='receiving' AND updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 15 MINUTE)")->execute();
    $db->prepare("UPDATE gallery_jobs SET status='failed',last_error='RETRY_LIMIT',lease_token=NULL,lease_until=NULL WHERE status='running' AND lease_until<UTC_TIMESTAMP() AND attempts>=3")->execute();
    $db->beginTransaction();
    try{
        // Upload jobs wait in the queue while web upload is off; they resume once it is enabled again.
        $uploads=gallery_upload_enabled()?'':" AND kind<>'upload'";
        $query=$db->query("SELECT * FROM gallery_jobs WHERE attempts<3 AND (status='queued' OR (status='running' AND lease_until<UTC_TIMESTAMP()))".$uploads." ORDER BY created_at,id LIMIT 1 FOR UPDATE");$job=$query->fetch();
        if(!$job){$db->commit();return null;}
        $job['lease_token']=bin2hex(random_bytes(32));
        $db->prepare("UPDATE gallery_jobs SET status='running',attempts=attempts+1,lease_token=?,lease_until=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 MINUTE),last_error=NULL WHERE id=?")->execute([$job['lease_token'],$job['id']]);
        $db->commit();return $job;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function gallery_expire_incoming(PDO $db,GalleryR2 $writer): void {
    $db->beginTransaction();
    try{
        $query=$db->query("SELECT id,payload FROM gallery_jobs WHERE kind='upload' AND ((status='failed' AND updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 7 DAY)) OR (status='expiring' AND updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 15 MINUTE))) ORDER BY updated_at LIMIT 1 FOR UPDATE");$job=$query->fetch();
        if(!$job){$db->commit();return;}
        $db->prepare("UPDATE gallery_jobs SET status='expiring',updated_at=UTC_TIMESTAMP() WHERE id=?")->execute([$job['id']]);$db->commit();
        $payload=json_decode($job['payload'],true,32,JSON_THROW_ON_ERROR);
        if(!empty($payload['incoming']))$writer->remove($payload['incoming']);
        $db->prepare("UPDATE gallery_jobs SET status='expired',last_error='INCOMING_EXPIRED' WHERE id=? AND status='expiring'")->execute([$job['id']]);
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();wedding_log('GALLERY_INCOMING_CLEANUP',$e);}
}
function gallery_job_lease(PDO $db,array $job,bool $lock=false): void {
    $query=$db->prepare('SELECT status,lease_token FROM gallery_jobs WHERE id=?'.($lock?' FOR UPDATE':''));$query->execute([$job['id']]);$current=$query->fetch();
    if(!$current||$current['status']!=='running'||!hash_equals((string)$current['lease_token'],$job['lease_token']))throw new AppException('GALLERY_LEASE','工作處理權已失效');
    $db->prepare('UPDATE gallery_jobs SET lease_until=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 MINUTE) WHERE id=? AND lease_token=?')->execute([$job['id'],$job['lease_token']]);
}
function gallery_job_actor(PDO $db,array $job,bool $lock=false): void {
    $query=$db->prepare("SELECT u.id FROM users u JOIN `groups` g ON g.id=u.group_id WHERE u.id=? AND u.status='active' AND g.is_locked=1".($lock?' FOR UPDATE':''));$query->execute([$job['created_by']]);
    if(!$query->fetchColumn())throw new AppException('GALLERY_ACTOR','建立工作的管理員已無權限');
}
function gallery_worker_photo(PDO $db,GalleryR2 $writer,array $job,array $payload,string $temp): string {
    $album=gallery_album_row($job['album_id'],(int)$job['wedding_id']);
    if($album['status']==='deleting')throw new AppException('GALLERY_ALBUM_DELETING','相簿正在刪除');
    if(!preg_match('/^[a-f0-9]{64}$/D',$payload['sha256']??''))throw new AppException('GALLERY_JOB','來源雜湊不正確');
    $query=$db->prepare("SELECT id,status FROM gallery_photos WHERE album_id=? AND sha256=?");$query->execute([$album['id'],$payload['sha256']]);$existing=$query->fetch();
    if($existing){if($existing['status']==='deleting')throw new AppException('GALLERY_JOB','同一照片正在刪除');$writer->remove($payload['incoming']);return $existing['id'];}
    $source=$temp.'/source';$writer->fetchFile($payload['incoming'],$source);
    if(filesize($source)!==$payload['size']||!hash_equals($payload['sha256'],hash_file('sha256',$source)))throw new AppException('GALLERY_SOURCE','來源完整性檢查失敗');
    $request=['source'=>$source,'output'=>$temp.'/build','wedding_id'=>(int)$job['wedding_id'],'album_id'=>$album['id'],'album_title'=>$album['title'],'original_name'=>$payload['original_name'],'sha256'=>$payload['sha256']];
    file_put_contents($temp.'/request.json',json_encode($request,JSON_UNESCAPED_UNICODE),LOCK_EX);
    $python=env_optional('GALLERY_PYTHON')??'/opt/gallery-venv/bin/python';$processor=env_optional('GALLERY_PROCESSOR')??'/opt/wedding-tools/docker/gallery/process_photo.py';
    $process=proc_open([$python,$processor,$temp.'/request.json'],[0=>['file','/dev/null','r'],1=>['file',$temp.'/encoder.out','w'],2=>['file',$temp.'/encoder.err','w']],$pipes);
    if(!is_resource($process))throw new AppException('GALLERY_PROCESSOR','照片處理工具無法啟動');
    $started=time();$heartbeat=0;$exit=-1;
    try{
        while(true){$status=proc_get_status($process);if(!$status['running']){$exit=$status['exitcode'];break;}if(time()-$started>480){proc_terminate($process,9);throw new AppException('GALLERY_PROCESSOR_TIMEOUT','照片處理逾時');}if(time()-$heartbeat>=5){gallery_job_lease($db,$job);$heartbeat=time();}usleep(500000);}
    }finally{proc_close($process);}
    if($exit!==0)throw new AppException('GALLERY_PROCESSOR','照片格式或處理驗證失敗');
    $rows=gallery_manifest($temp.'/build/manifest.jsonl');if(count($rows)!==1||$rows[0]['album_id']!==$album['id']||$rows[0]['sha256']!==$payload['sha256'])throw new AppException('GALLERY_JOB','處理結果範圍不符');
    $row=$rows[0];
    $sequence=$db->prepare('SELECT GREATEST(COALESCE(MAX(sort_order),0),0)+10 FROM gallery_photos WHERE album_id=?');$sequence->execute([$album['id']]);
    $row['sort_order']=min(2147483647,(int)$sequence->fetchColumn());$rows[0]=$row;
    // Keep an object receipt for safe reconciliation after a crash. Never infer
    // ownership from a lost PUT response or delete immutable shared objects on failure.
    $payload['outputs']=array_map(fn($file)=>array_diff_key($file,['path'=>true]),$row['files']);
    $db->prepare('UPDATE gallery_jobs SET payload=? WHERE id=? AND lease_token=?')->execute([json_encode($payload,JSON_UNESCAPED_UNICODE),$job['id'],$job['lease_token']]);
    foreach($row['files'] as $kind=>$file){gallery_job_lease($db,$job);if(!hash_equals($file['sha256'],hash_file('sha256',$file['path'])))throw new AppException('GALLERY_FILE','產物完整性檢查失敗');$writer->putFile($file['key'],$file['path'],$file['mime'],$file['sha256'],$kind==='original');}
    gallery_import($db,$rows,[$writer,'verify'],true,function(PDO $db)use($job){gallery_job_lease($db,$job,true);gallery_job_actor($db,$job,true);$album=gallery_album_row($job['album_id'],(int)$job['wedding_id'],true);if($album['status']==='deleting')throw new AppException('GALLERY_ALBUM_DELETING','相簿正在刪除');});
    $writer->remove($payload['incoming']);return $row['photo_id'];
}
function gallery_worker_delete_photo(PDO $db,GalleryR2 $writer,array $job,string $id): void {
    gallery_job_lease($db,$job);$query=$db->prepare("SELECT p.* FROM gallery_photos p JOIN gallery_albums a ON a.id=p.album_id WHERE p.id=? AND p.album_id=? AND a.wedding_id=?");$query->execute([gallery_id($id),$job['album_id'],$job['wedding_id']]);$photo=$query->fetch();if(!$photo)return;
    if($photo['status']!=='deleting')throw new AppException('GALLERY_DELETE_STATE','照片未標記刪除');
    // GA42: the 2048px grid image (GA37) is removed too; it was left in R2 before.
    foreach(['thumbnail_key','medium_key','preview_key','original_key'] as $column){if(empty($photo[$column]))continue;gallery_job_lease($db,$job);$writer->remove($photo[$column]);}
    $db->beginTransaction();try{gallery_job_lease($db,$job,true);$db->prepare('UPDATE gallery_albums SET cover_photo_id=NULL WHERE id=? AND cover_photo_id=?')->execute([$job['album_id'],$id]);$db->prepare("DELETE FROM gallery_photos WHERE id=? AND album_id=? AND status='deleting'")->execute([$id,$job['album_id']]);$db->commit();}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
// GA36: build a member's ZIP from a fixed photo list, streamed from R2 originals into a private multipart object.
function gallery_worker_archive(PDO $db,GalleryR2 $writer,array $job,array $payload): array {
    $query=$db->prepare("SELECT * FROM gallery_members WHERE id=? AND wedding_id=? AND status='active'");$query->execute([gallery_id($payload['member_id']??''),$job['wedding_id']]);$member=$query->fetch();
    if(!$member)throw new AppException('GALLERY_DENIED','成員已停用');
    $album=gallery_allowed_album($job['album_id'],$member,true);
    $ids=array_map('gallery_id',$payload['photo_ids']??[]);if(!$ids)throw new AppException('GALLERY_ARCHIVE_CHANGED','沒有照片');
    $rows=[];foreach(array_chunk($ids,500) as $chunk){$query=$db->prepare("SELECT id,original_key,original_name,photo_no,name_date,mime_type,file_size FROM gallery_photos WHERE album_id=? AND status='ready' AND id IN (".implode(',',array_fill(0,count($chunk),'?')).")");$query->execute(array_merge([$album['id']],$chunk));foreach($query->fetchAll() as $row)$rows[$row['id']]=$row;}
    if(count($rows)!==count($ids))throw new AppException('GALLERY_ARCHIVE_CHANGED','照片已變更');
    $ordered=array_map(fn($id)=>$rows[$id],$ids);$bytes=array_sum(array_map(fn($r)=>(int)$r['file_size'],$ordered));
    if($bytes>GALLERY_ARCHIVE_MAX_BYTES)throw new AppException('GALLERY_ARCHIVE_TOO_LARGE','超過上限');
    $key=gallery_archive_key($job['id']);
    // A previous attempt (worker crash) may have left an unfinished multipart upload.
    if(!empty($payload['upload_id']))$writer->archiveAbort($key,$payload['upload_id']);
    $save=function()use($db,$job,&$payload){gallery_job_lease($db,$job);$db->prepare('UPDATE gallery_jobs SET payload=? WHERE id=? AND lease_token=?')->execute([json_encode($payload,JSON_UNESCAPED_UNICODE),$job['id'],$job['lease_token']]);};
    $uploadId=$writer->archiveStart($key);$payload['key']=$key;$payload['upload_id']=$uploadId;$payload['progress']=0;$payload['bytes']=$bytes;$save();
    $partSize=8*1024*1024;$buffer='';$parts=[];
    $flush=function(bool $last)use($writer,$key,$uploadId,$partSize,&$buffer,&$parts){
        while(strlen($buffer)>=$partSize||($last&&$buffer!=='')){$take=$last&&strlen($buffer)<$partSize?strlen($buffer):$partSize;$parts[]=$writer->archivePart($key,$uploadId,count($parts)+1,substr($buffer,0,$take));$buffer=(string)substr($buffer,$take);}
    };
    try{
        $zip=new GalleryZipWriter(function(string $data)use(&$buffer,$flush){$buffer.=$data;if(strlen($buffer)>=8*1024*1024)$flush(false);});
        $names=gallery_archive_names(array_map(fn($r)=>gallery_photo_name($r,$album['code']),$ordered));$beat=time();
        foreach($ordered as $i=>$row){
            $stream=$writer->openRead($row['original_key']);
            try{$zip->addFile($names[$i],function()use($stream,$db,$job,&$beat){if(time()-$beat>=5){gallery_job_lease($db,$job);$beat=time();}while(!$stream->eof()){$chunk=(string)$stream->read(1048576);if($chunk!=='')return $chunk;}return '';},(int)$row['file_size']);}finally{$stream->close();}
            $payload['progress']=$i+1;if(time()-$beat>=3||$i===count($ordered)-1){$save();$beat=time();}
        }
        $size=$zip->finish();$flush(true);
        gallery_job_lease($db,$job);$writer->archiveComplete($key,$uploadId,$parts,$size);
    }catch(Throwable $e){try{$writer->archiveAbort($key,$uploadId);}catch(Throwable){}throw $e;}
    unset($payload['upload_id']);$payload['size']=$size;$payload['count']=count($ordered);
    return $payload;
}
// GA36: delete ZIP objects 1 hour after they finished (and leftovers of failed attempts).
function gallery_expire_archives(PDO $db,GalleryR2 $writer): void {
    try{
        $query=$db->query("SELECT id,payload FROM gallery_jobs WHERE kind='archive' AND status IN ('done','failed') AND updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL ".GALLERY_ARCHIVE_TTL." SECOND) ORDER BY updated_at LIMIT 1");$job=$query->fetch();
        if(!$job)return;$payload=json_decode($job['payload'],true,32,JSON_THROW_ON_ERROR);$key=gallery_archive_key($job['id']);
        if(!empty($payload['upload_id']))$writer->archiveAbort($key,$payload['upload_id']);
        $writer->remove($key);
        $db->prepare("UPDATE gallery_jobs SET status='expired',last_error=IF(status='failed',last_error,'ARCHIVE_EXPIRED') WHERE id=? AND status IN ('done','failed')")->execute([$job['id']]);
    }catch(Throwable $e){wedding_log('GALLERY_ARCHIVE_CLEANUP',$e);}
}
function gallery_execute_job(PDO $db,GalleryR2 $writer,array $job): void {
    $temp=sys_get_temp_dir().'/gallery-job-'.gallery_id($job['id']).'-'.bin2hex(random_bytes(4));
    if(!mkdir($temp,0700))throw new AppException('GALLERY_TEMP','暫存目錄建立失敗');
    try{
        if($job['kind']!=='archive')gallery_job_actor($db,$job);gallery_job_lease($db,$job);$payload=json_decode($job['payload'],true,32,JSON_THROW_ON_ERROR);$photoId=null;
        if($job['kind']==='upload')$photoId=gallery_worker_photo($db,$writer,$job,$payload,$temp);
        elseif($job['kind']==='archive'){$payload=gallery_worker_archive($db,$writer,$job,$payload);$db->prepare("UPDATE gallery_jobs SET payload=? WHERE id=? AND lease_token=?")->execute([json_encode($payload,JSON_UNESCAPED_UNICODE),$job['id'],$job['lease_token']]);}
        elseif($job['kind']==='delete_photo')gallery_worker_delete_photo($db,$writer,$job,$payload['id']);
        elseif($job['kind']==='delete_album'){
            $album=gallery_album_row($job['album_id'],(int)$job['wedding_id']);if($album['status']!=='deleting')throw new AppException('GALLERY_DELETE_STATE','相簿未標記刪除');
            $query=$db->prepare('SELECT id FROM gallery_photos WHERE album_id=?');$query->execute([$album['id']]);foreach($query->fetchAll() as $photo)gallery_worker_delete_photo($db,$writer,$job,$photo['id']);
            $db->beginTransaction();try{gallery_job_lease($db,$job,true);$db->prepare('DELETE FROM gallery_album_acl WHERE album_id=?')->execute([$album['id']]);$db->prepare("DELETE FROM gallery_albums WHERE id=? AND status='deleting'")->execute([$album['id']]);$db->commit();}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        }else throw new AppException('GALLERY_JOB','不支援的工作類型');
        $db->prepare("UPDATE gallery_jobs SET status='done',result_photo_id=?,lease_token=NULL,lease_until=NULL,last_error=NULL WHERE id=? AND lease_token=?")->execute([$photoId,$job['id'],$job['lease_token']]);
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();$category=$e instanceof AppException?$e->category:'GALLERY_WORK_FAILED';
        $db->prepare("UPDATE gallery_jobs SET status='failed',last_error=?,lease_token=NULL,lease_until=NULL WHERE id=? AND lease_token=?")->execute([$category,$job['id'],$job['lease_token']]);
        wedding_log('GALLERY_WORKER',$e);
    }finally{
        // Only this fresh, fixed-prefix directory is removed; never touch source folders.
        $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($iterator as $item){if($item->isDir())rmdir($item->getPathname());else unlink($item->getPathname());}rmdir($temp);
    }
}
