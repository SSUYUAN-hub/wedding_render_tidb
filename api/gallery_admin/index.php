<?php
require dirname(__DIR__,2).'/includes/gallery/admin.php';
gallery_api(function(){
    gallery_admin();$db=getDB();$wid=currentWeddingId();$action=$_GET['action']??'';
    if($_SERVER['REQUEST_METHOD']==='GET'){
        if($action==='albums'){
            $query=$db->prepare("SELECT a.*,(SELECT COUNT(*) FROM gallery_photos p WHERE p.album_id=a.id AND p.status<>'deleting') AS photo_count FROM gallery_albums a WHERE wedding_id=? ORDER BY sort_order,id");$query->execute([$wid]);$rows=$query->fetchAll();
            foreach($rows as &$row){$cover=$db->prepare("SELECT thumbnail_key FROM gallery_photos WHERE album_id=? AND status='ready' ORDER BY (id=?) DESC,sort_order,id LIMIT 1");$cover->execute([$row['id'],$row['cover_photo_id']]);$key=$cover->fetchColumn();$row['cover']=$key?gallery_storage()->signedRead($key):null;}
            gallery_json(['albums'=>$rows,'write_enabled'=>env_bool('GALLERY_WRITE_ENABLED',false),'worker_enabled'=>env_bool('GALLERY_WORKER_ENABLED',false),'upload_enabled'=>gallery_upload_enabled()]);
        }
        if($action==='photos'){
            $album=gallery_album_row($_GET['album']??'',$wid);$offset=max(0,min(100000,(int)($_GET['offset']??0)));$count=$db->prepare("SELECT COUNT(*) FROM gallery_photos WHERE album_id=? AND status<>'deleting'");$count->execute([$album['id']]);$album['photo_count']=(int)$count->fetchColumn();$album['cover']=null;if($album['cover_photo_id']){$cover=$db->prepare("SELECT * FROM gallery_photos WHERE id=? AND album_id=? AND status<>'deleting'");$cover->execute([$album['cover_photo_id'],$album['id']]);$row=$cover->fetch();if($row)$album['cover']=gallery_photo_admin($row,$album['code']);}
            $query=$db->prepare('SELECT * FROM gallery_photos WHERE album_id=? ORDER BY sort_order,id LIMIT 61 OFFSET '.$offset);$query->execute([$album['id']]);$rows=$query->fetchAll();$hasMore=count($rows)>60;if($hasMore)array_pop($rows);
            gallery_json(['album'=>$album,'photos'=>array_map(fn($r)=>gallery_photo_admin($r,$album['code']),$rows),'next'=>$hasMore?$offset+60:null,'pending_upload_jobs'=>gallery_pending_upload_jobs($db,$album['id']),'pending_deletes'=>gallery_pending_deletes($db,$album['id'])]);
        }
        // GA46: lets the browser skip processing a photo the album already has.
        if($action==='photo_exists'){
            $album=gallery_album_row($_GET['album']??'',$wid);$sha=$_GET['sha']??'';if(!is_string($sha)||!preg_match('/^[a-f0-9]{64}$/D',$sha))throw new AppException('GALLERY_INPUT','照片識別碼不正確');
            $query=$db->prepare('SELECT COUNT(*) FROM gallery_photos WHERE album_id=? AND sha256=?');$query->execute([$album['id'],$sha]);gallery_json(['exists'=>(int)$query->fetchColumn()>0]);
        }
        if($action==='preview'){
            $query=$db->prepare("SELECT p.* FROM gallery_photos p JOIN gallery_albums a ON a.id=p.album_id WHERE p.id=? AND a.wedding_id=? AND p.status<>'deleting'");$query->execute([gallery_id($_GET['id']??''),$wid]);$photo=$query->fetch();if(!$photo)throw new AppException('GALLERY_DENIED','找不到照片');gallery_json(['url'=>gallery_storage()->signedRead($photo['preview_key'])]);
        }
        if($action==='members'){$query=$db->prepare('SELECT id,account,display_name,status FROM gallery_members WHERE wedding_id=? ORDER BY display_name,id');$query->execute([$wid]);$members=$query->fetchAll();$query=$db->prepare('SELECT c.album_id,c.member_id,c.can_download FROM gallery_album_acl c JOIN gallery_albums a ON a.id=c.album_id JOIN gallery_members m ON m.id=c.member_id WHERE a.wedding_id=? AND m.wedding_id=?');$query->execute([$wid,$wid]);gallery_json(['members'=>$members,'acl'=>$query->fetchAll()]);}
        if($action==='jobs'){$query=$db->prepare('SELECT j.id,j.album_id,j.kind,j.status,j.attempts,j.last_error,j.created_at,j.updated_at,a.title AS album_title,(JSON_EXTRACT(j.payload,\'$.direct\') IS NOT NULL) AS direct FROM gallery_jobs j LEFT JOIN gallery_albums a ON a.id=j.album_id WHERE j.wedding_id=? AND j.kind<>\'archive\' ORDER BY j.created_at DESC,j.id DESC LIMIT 100');$query->execute([$wid]);gallery_json($query->fetchAll());}
        if($action==='logs'){$query=$db->prepare('SELECT l.id,m.display_name,a.title,a.code,p.original_name,p.photo_no,p.name_date,p.mime_type,l.resource_type,l.terms_version,l.issued_at,l.expires_at FROM gallery_download_logs l JOIN gallery_members m ON m.id=l.member_id LEFT JOIN gallery_albums a ON a.id=l.album_id LEFT JOIN gallery_photos p ON p.id=l.resource_id WHERE m.wedding_id=? ORDER BY l.issued_at DESC,l.id DESC LIMIT 100');$query->execute([$wid]);
            // GA51: the log shows the photo's current name (the same name the family downloads).
            gallery_json(array_map(function($l){$l['original_name']=$l['original_name']===null?null:gallery_photo_name($l,$l['code']);return array_diff_key($l,array_flip(['code','photo_no','name_date','mime_type']));},$query->fetchAll()));}
        gallery_json('找不到操作',404);
    }
    gallery_post();$input=gallery_input();$db->beginTransaction();
    try{
        gallery_admin_lock($db);$result=[];
        if($action==='album_create'){
            $id=gallery_new_id();$db->prepare("INSERT INTO gallery_albums(id,wedding_id,title,code,status) VALUES(?,?,?,?,'draft')")->execute([$id,$wid,gallery_text($input['title']??null,150),gallery_next_album_code($db,$wid)]);$result=['id'=>$id];
        }elseif($action==='album_save'){
            $album=gallery_album_row($input['id']??'',$wid,true);if($album['status']==='deleting')throw new AppException('GALLERY_INPUT','相簿正在刪除');
            $status=$input['status']??'';if(!in_array($status,['draft','published','hidden'],true))throw new AppException('GALLERY_INPUT','相簿狀態不正確');
            // GA48: the page no longer sends cover_photo_id; then the current cover is kept.
            $cover=array_key_exists('cover_photo_id',$input)?$input['cover_photo_id']:$album['cover_photo_id'];if($cover!==null&&$cover!==''){$query=$db->prepare("SELECT id FROM gallery_photos WHERE id=? AND album_id=? AND status='ready'");$query->execute([gallery_id($cover),$album['id']]);if(!$query->fetchColumn())throw new AppException('GALLERY_INPUT','封面必須是此相簿內可用的照片');}else $cover=null;
            $order=$input['sort_order']??0;if(!is_int($order)||abs($order)>1000000)throw new AppException('GALLERY_INPUT','排序數字不正確');
            $db->prepare('UPDATE gallery_albums SET title=?,description=?,status=?,cover_photo_id=?,sort_order=? WHERE id=?')->execute([gallery_text($input['title']??null,150),gallery_text($input['description']??'',2000,true),$status,$cover,$order,$album['id']]);
        }elseif($action==='album_cover'){
            // GA48: set or clear only the cover, from the photo grid; other album settings stay as saved.
            $album=gallery_album_row($input['album_id']??'',$wid,true);if($album['status']==='deleting')throw new AppException('GALLERY_INPUT','相簿正在刪除');
            $cover=$input['photo_id']??null;
            if($cover!==null){$query=$db->prepare("SELECT id FROM gallery_photos WHERE id=? AND album_id=? AND status='ready'");$query->execute([gallery_id($cover),$album['id']]);if(!$query->fetchColumn())throw new AppException('GALLERY_INPUT','封面必須是此相簿內可瀏覽的照片');}
            $db->prepare('UPDATE gallery_albums SET cover_photo_id=? WHERE id=?')->execute([$cover,$album['id']]);
        }elseif($action==='albums_order'){
            // GA45: the admin page saves the whole album order at once; sort_order becomes each album's position.
            $ids=$input['ids']??null;if(!is_array($ids)||!count($ids)||count($ids)>1000)throw new AppException('GALLERY_INPUT','相簿順序清單不正確');
            $ids=array_values(array_map('gallery_id',$ids));if(count(array_unique($ids))!==count($ids))throw new AppException('GALLERY_INPUT','相簿順序清單不正確');
            $query=$db->prepare("SELECT id FROM gallery_albums WHERE wedding_id=? AND status<>'deleting' FOR UPDATE");$query->execute([$wid]);$live=$query->fetchAll(PDO::FETCH_COLUMN);
            if(count($live)!==count($ids)||array_diff($live,$ids))throw new AppException('GALLERY_INPUT','相簿清單已變更，請重新整理後再調整順序');
            $update=$db->prepare('UPDATE gallery_albums SET sort_order=? WHERE id=?');foreach($ids as $i=>$id)$update->execute([$i,$id]);
        }elseif($action==='member_save'){
            $name=gallery_text($input['display_name']??null,100);$status=$input['status']??'active';if(!in_array($status,['active','disabled'],true))throw new AppException('GALLERY_INPUT','成員狀態不正確');
            $id=$input['id']??null;$password=$input['password']??'';if(!is_string($password)||strlen($password)>72||($password!==''&&strlen($password)<8))throw new AppException('GALLERY_INPUT','密碼須為8至72個位元組');
            if($id){$query=$db->prepare('SELECT * FROM gallery_members WHERE id=? AND wedding_id=? FOR UPDATE');$query->execute([gallery_id($id),$wid]);$member=$query->fetch();if(!$member)throw new AppException('GALLERY_DENIED','找不到成員');$hash=$password!==''?password_hash($password,PASSWORD_DEFAULT):$member['password_hash'];$db->prepare('UPDATE gallery_members SET display_name=?,status=?,password_hash=?,auth_version=auth_version+1 WHERE id=?')->execute([$name,$status,$hash,$id]);}
            else{if($password==='')throw new AppException('GALLERY_INPUT','請設定成員密碼');$account=gallery_text($input['account']??null,100);if(!preg_match('/^[A-Za-z0-9_.-]{3,100}$/D',$account))throw new AppException('GALLERY_INPUT','帳號須為3至100碼英數字、點、底線或連字號');$query=$db->prepare('SELECT id FROM gallery_members WHERE account=?');$query->execute([$account]);if($query->fetchColumn())throw new AppException('GALLERY_INPUT','此家庭帳號已存在');$id=gallery_new_id();$db->prepare('INSERT INTO gallery_members(id,wedding_id,account,display_name,password_hash,status) VALUES(?,?,?,?,?,?)')->execute([$id,$wid,$account,$name,password_hash($password,PASSWORD_DEFAULT),$status]);}$result=['id'=>$id];
        }elseif($action==='acl_save'){
            $id=gallery_id($input['member_id']??'');$query=$db->prepare('SELECT id FROM gallery_members WHERE id=? AND wedding_id=? FOR UPDATE');$query->execute([$id,$wid]);if(!$query->fetchColumn())throw new AppException('GALLERY_DENIED','找不到成員');
            $permissions=$input['permissions']??null;if(!is_array($permissions)||count($permissions)>1000)throw new AppException('GALLERY_INPUT','權限清單不正確');
            foreach($permissions as $aid=>$level){gallery_album_row($aid,$wid,true);if(!is_int($level)||!in_array($level,[0,1,2],true))throw new AppException('GALLERY_INPUT','權限設定不正確');$db->prepare('DELETE FROM gallery_album_acl WHERE album_id=? AND member_id=?')->execute([$aid,$id]);if($level>0)$db->prepare('INSERT INTO gallery_album_acl(album_id,member_id,can_download) VALUES(?,?,?)')->execute([$aid,$id,$level===2?1:0]);}
        }elseif($action==='photo_save'){
            $album=gallery_album_row($input['album_id']??'',$wid,true);$id=gallery_id($input['id']??'');$status=$input['status']??'';$order=$input['sort_order']??0;
            if(!in_array($status,['ready','hidden'],true)||!is_int($order)||abs($order)>1000000)throw new AppException('GALLERY_INPUT','照片狀態或排序不正確');
            $query=$db->prepare("SELECT id,name_date_source,created_at FROM gallery_photos WHERE id=? AND album_id=? AND status<>'deleting' FOR UPDATE");$query->execute([$id,$album['id']]);$photo=$query->fetch();if(!$photo)throw new AppException('GALLERY_DENIED','找不到照片');$db->prepare('UPDATE gallery_photos SET status=?,sort_order=? WHERE id=?')->execute([$status,$order,$id]);
            // GA51: a photo without an EXIF shooting date uses the upload date in its name, or a date the admin chooses (null = upload date).
            if(array_key_exists('name_date',$input)){
                $date=$input['name_date'];
                if($photo['name_date_source']==='exif')throw new AppException('GALLERY_INPUT','這張照片的拍攝時間已從照片讀取，不能修改');
                if($date===null){$db->prepare("UPDATE gallery_photos SET name_date=?,name_date_source='upload' WHERE id=?")->execute([substr((string)$photo['created_at'],0,10),$id]);}
                else{
                    if(!is_string($date)||!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])||(int)$m[1]<1900||(int)$m[1]>2100)throw new AppException('GALLERY_INPUT','拍攝日期格式不正確');
                    $db->prepare("UPDATE gallery_photos SET name_date=?,name_date_source='manual' WHERE id=?")->execute([$date,$id]);
                }
            }
        }elseif($action==='photos_delete'||$action==='album_delete'){
            gallery_writer_config();$album=gallery_album_row($input['album_id']??'',$wid,true);
            if(($input['confirmed']??false)!==true)throw new AppException('GALLERY_INPUT','請確認要刪除的範圍');
            if($album['status']==='deleting')throw new AppException('GALLERY_INPUT','相簿正在刪除');
            if(gallery_pending_uploads($db,$album['id']))throw new AppException('GALLERY_INPUT','請先等待此相簿的上傳處理完成，再刪除');
            if($action==='album_delete'){$db->prepare("UPDATE gallery_albums SET status='deleting' WHERE id=?")->execute([$album['id']]);$db->prepare("UPDATE gallery_photos SET status='deleting' WHERE album_id=?")->execute([$album['id']]);$result=['job_id'=>gallery_queue($db,$wid,$album['id'],'delete_album',[])];}
            else{$ids=$input['ids']??null;if(!is_array($ids)||!count($ids)||count($ids)>500)throw new AppException('GALLERY_INPUT','每次請選擇1至500張照片');$ids=array_values(array_unique(array_map('gallery_id',$ids)));$jobs=[];foreach($ids as $id){$query=$db->prepare("SELECT id FROM gallery_photos WHERE id=? AND album_id=? AND status<>'deleting' FOR UPDATE");$query->execute([$id,$album['id']]);if(!$query->fetchColumn())throw new AppException('GALLERY_DENIED','照片範圍不正確');$db->prepare("UPDATE gallery_photos SET status='deleting' WHERE id=?")->execute([$id]);$jobs[]=gallery_queue($db,$wid,$album['id'],'delete_photo',['id'=>$id]);}$result=['jobs'=>$jobs];}
        }elseif($action==='job_retry'){
            gallery_writer_config();$id=gallery_id($input['id']??'');$query=$db->prepare("SELECT * FROM gallery_jobs WHERE id=? AND wedding_id=? AND status='failed' AND kind<>'archive' FOR UPDATE");$query->execute([$id,$wid]);$job=$query->fetch();if(!$job)throw new AppException('GALLERY_DENIED','找不到可重試的工作');if($job['kind']==='upload'){if(!empty(json_decode($job['payload'],true)['direct']))throw new AppException('GALLERY_INPUT','這張照片請在相簿頁重新上傳');gallery_require_upload();}$album=gallery_album_row($job['album_id'],$wid,true);if($job['kind']==='upload'&&$album['status']==='deleting')throw new AppException('GALLERY_INPUT','相簿正在刪除，無法重試上傳');$db->prepare("UPDATE gallery_jobs SET status='queued',attempts=0,last_error=NULL,lease_token=NULL,lease_until=NULL,created_by=? WHERE id=?")->execute([currentUser()['id'],$id]);
        }else throw new AppException('GALLERY_INPUT','找不到操作');
        $db->commit();gallery_json($result);
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
});
