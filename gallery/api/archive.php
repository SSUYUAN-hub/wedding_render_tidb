<?php
// GA36: ZIP download jobs for family members. Create (fixed photo list) → poll → download (re-authorized, logged).
require dirname(__DIR__,2).'/includes/gallery/auth.php';
require_once dirname(__DIR__,2).'/includes/gallery/archive.php';
gallery_api(function(){
    if(($_SERVER['REQUEST_METHOD']??'')==='GET'){
        $member=gallery_member();gallery_json(gallery_archive_status(gallery_archive_job($_GET['id']??'',$member)));
    }
    gallery_session();gallery_post();$input=gallery_input();$action=$input['action']??'';$db=getDB();
    if($action==='create'){
        if(($input['accepted']??false)!==true||($input['terms_version']??'')!==GALLERY_TERMS_VERSION)throw new AppException('GALLERY_INPUT','請確認目前版本的私人使用範圍');
        $db->beginTransaction();
        try{
            $member=gallery_member(true);$album=gallery_allowed_album(is_string($input['album_id']??null)?$input['album_id']:'',$member,true,true);
            $query=$db->prepare("SELECT id,file_size FROM gallery_photos WHERE album_id=? AND status='ready' ORDER BY sort_order,id");$query->execute([$album['id']]);$rows=$query->fetchAll();
            if(($input['all']??false)===true){$picked=$rows;}
            else{
                $ids=$input['photo_ids']??null;if(!is_array($ids)||count($ids)<2||count($ids)>20000)throw new AppException('GALLERY_INPUT','請選擇至少兩張照片');
                $wanted=array_flip(array_map('gallery_id',$ids));$picked=array_values(array_filter($rows,fn($r)=>isset($wanted[$r['id']])));
                if(count($picked)!==count($wanted))throw new AppException('GALLERY_INPUT','照片範圍已變更，請重新整理後再選取');
            }
            if(!$picked)throw new AppException('GALLERY_INPUT','這本相簿目前沒有照片');
            $bytes=array_sum(array_map(fn($r)=>(int)$r['file_size'],$picked));
            if($bytes>GALLERY_ARCHIVE_MAX_BYTES)throw new AppException('GALLERY_INPUT','超過單一 ZIP 4GB 上限（約 '.round($bytes/1e9,2).' GB），請分批選取');
            $ids=array_column($picked,'id');$fingerprint=hash('sha256',$album['id'].'|'.implode(',',$ids));
            // Same member + same fixed list: reuse the running job or a ZIP that still has download time left.
            $query=$db->prepare("SELECT *,(updated_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL ".GALLERY_ARCHIVE_DOWNLOAD_WINDOW." SECOND)) AS fresh FROM gallery_jobs WHERE kind='archive' AND wedding_id=? AND album_id=? AND payload LIKE ? AND (status IN ('queued','running') OR (status='done' AND updated_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL ".(GALLERY_ARCHIVE_DOWNLOAD_WINDOW-600)." SECOND))) ORDER BY created_at DESC LIMIT 5");
            $query->execute([$member['wedding_id'],$album['id'],'%"fingerprint":"'.$fingerprint.'"%']);
            foreach($query->fetchAll() as $job){if(hash_equals($member['id'],(string)(gallery_archive_payload($job)['member_id']??''))){$db->commit();gallery_json(gallery_archive_status($job));}}
            $query=$db->prepare("SELECT COUNT(*) FROM gallery_jobs WHERE kind='archive' AND wedding_id=? AND status IN ('queued','running') AND payload LIKE ?");$query->execute([$member['wedding_id'],'%"member_id":"'.$member['id'].'"%']);
            if((int)$query->fetchColumn()>=GALLERY_ARCHIVE_ACTIVE_PER_MEMBER)throw new AppException('GALLERY_INPUT','已有 ZIP 正在準備，請等完成後再試');
            $id=gallery_new_id();$payload=['member_id'=>$member['id'],'fingerprint'=>$fingerprint,'photo_ids'=>$ids,'bytes'=>$bytes,'progress'=>0];
            $db->prepare("INSERT INTO gallery_jobs(id,wedding_id,album_id,kind,payload,status,created_by) VALUES(?,?,?,'archive',?,'queued',0)")->execute([$id,$member['wedding_id'],$album['id'],json_encode($payload,JSON_UNESCAPED_UNICODE)]);
            $db->commit();
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        gallery_json(gallery_archive_status(gallery_archive_job($id,$member)));
    }
    if($action==='download'){
        $db->beginTransaction();
        try{
            $member=gallery_member(true);$job=gallery_archive_job($input['job_id']??'',$member,true);
            if($job['status']!=='done'||!(int)$job['fresh'])throw new AppException('GALLERY_INPUT','這份 ZIP 已過期或尚未完成，請重新打包');
            $album=gallery_allowed_album($job['album_id'],$member,true,true);$payload=gallery_archive_payload($job);$ids=$payload['photo_ids'];
            $ready=0;foreach(array_chunk($ids,500) as $chunk){$query=$db->prepare("SELECT COUNT(*) FROM gallery_photos WHERE album_id=? AND status='ready' AND id IN (".implode(',',array_fill(0,count($chunk),'?')).")");$query->execute(array_merge([$album['id']],$chunk));$ready+=(int)$query->fetchColumn();}
            if($ready!==count($ids))throw new AppException('GALLERY_INPUT','相簿內容已變更，請重新選取後再打包');
            $url=gallery_storage()->signedRead(gallery_archive_key($job['id']),300,gallery_archive_filename($album['title'],count($ids)));
            $db->prepare("INSERT INTO gallery_download_logs(id,member_id,album_id,resource_type,resource_id,terms_version,accepted_at,issued_at,expires_at) VALUES(?,?,?,'archive',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 300 SECOND))")->execute([gallery_new_id(),$member['id'],$album['id'],$job['id'],GALLERY_TERMS_VERSION]);
            $db->commit();gallery_json(['url'=>$url,'expires_in'=>300]);
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
    gallery_json('找不到操作',404);
});
