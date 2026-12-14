<?php
require_once __DIR__ . '/web.php';
function gallery_session(): void {
    if(session_status()===PHP_SESSION_ACTIVE)return;
    session_name('FAMILY_GALLERY');
    session_set_cookie_params(['lifetime'=>0,'path'=>'/wedding/gallery/','secure'=>(bool)ini_get('session.cookie_secure'),'httponly'=>true,'samesite'=>'Lax']);
    session_start();
    if(empty($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(32));
}
function gallery_member_fingerprint(array $row): string {
    return hash_hmac('sha256',implode('|',[$row['id'],$row['password_hash'],$row['auth_version'],$row['status'],$row['wedding_id']]),session_fingerprint_key());
}
function gallery_member(bool $lock=false): array {
    gallery_session();$id=$_SESSION['gallery_member_id']??null;
    if(!gallery_uuid($id)||time()-(int)($_SESSION['gallery_last_seen']??0)>43200)throw new AppException('GALLERY_LOGIN','請先登入家庭相簿');
    $query=getDB()->prepare('SELECT * FROM gallery_members WHERE id=?'.($lock?' FOR UPDATE':''));$query->execute([$id]);$row=$query->fetch();
    if(!$row||$row['status']!=='active'||!hash_equals(gallery_member_fingerprint($row),(string)($_SESSION['gallery_fp']??''))){
        unset($_SESSION['gallery_member_id'],$_SESSION['gallery_fp']);throw new AppException('GALLERY_LOGIN','登入已失效，請重新登入');
    }
    $_SESSION['gallery_last_seen']=time();return $row;
}
function gallery_member_page(): array {
    gallery_enabled();try{return gallery_member();}catch(AppException){header('Location: /wedding/gallery/login.php');exit;}
}
function gallery_allowed_album(string $id,array $member,bool $download=false,bool $lock=false): array {
    $query=getDB()->prepare("SELECT a.*,c.can_download FROM gallery_albums a JOIN gallery_album_acl c ON c.album_id=a.id WHERE a.id=? AND a.wedding_id=? AND c.member_id=? AND a.status='published'".($lock?' FOR UPDATE':''));
    $query->execute([gallery_id($id),$member['wedding_id'],$member['id']]);$row=$query->fetch();
    if(!$row||($download&&(int)$row['can_download']!==1))throw new AppException('GALLERY_DENIED','找不到可使用的相簿或下載權限');return $row;
}
// GA39: one source for the member's album list (API and server-rendered entry page).
// $signCover=false keeps signed URLs out of HTML; covers are then authorized on demand.
function gallery_member_albums(array $member,bool $signCover=true): array {
    $db=getDB();
    $query=$db->prepare("SELECT a.id,a.title,a.description,a.cover_photo_id,c.can_download,(SELECT COUNT(*) FROM gallery_photos p WHERE p.album_id=a.id AND p.status='ready') AS photo_count FROM gallery_albums a JOIN gallery_album_acl c ON c.album_id=a.id WHERE a.wedding_id=? AND c.member_id=? AND a.status='published' ORDER BY a.sort_order,a.id");
    $query->execute([$member['wedding_id'],$member['id']]);$albums=$query->fetchAll();
    foreach($albums as &$album){$cover=$db->prepare("SELECT id,thumbnail_key,preview_width,preview_height FROM gallery_photos WHERE album_id=? AND status='ready' ORDER BY (id=?) DESC,sort_order,id LIMIT 1");$cover->execute([$album['id'],$album['cover_photo_id']]);$photo=$cover->fetch();$album['cover']=$photo&&$signCover?gallery_storage()->signedRead($photo['thumbnail_key'],300):null;$album['cover_photo']=$photo?['id'=>$photo['id'],'width'=>(int)$photo['preview_width'],'height'=>(int)$photo['preview_height']]:null;unset($album['cover_photo_id']);$album['can_download']=(bool)$album['can_download'];$album['photo_count']=(int)$album['photo_count'];}
    unset($album);return $albums;
}
