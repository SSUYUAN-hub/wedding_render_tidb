<?php
require_once dirname(__DIR__) . '/db.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/manifest.php';
require_once __DIR__ . '/r2.php';
require_once __DIR__ . '/names.php';

const GALLERY_TERMS_VERSION = '2026-12-12-v1';
const GALLERY_TERMS = '照片僅供家庭成員私人保存與欣賞；未經相關當事人同意，請勿公開發布、轉傳至家庭範圍外或作商業使用。';
function gallery_enabled(): void {
    if (!env_bool('GALLERY_ENABLED', false)) { http_response_code(404); exit('相簿尚未開放'); }
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
}
function gallery_id(mixed $id): string {
    if (!gallery_uuid($id)) throw new AppException('GALLERY_INPUT', '相簿或照片代碼不正確');
    return $id;
}
function gallery_new_id(): string {
    $bytes=random_bytes(16);$bytes[6]=chr((ord($bytes[6])&15)|64);$bytes[8]=chr((ord($bytes[8])&63)|128);
    $hex=bin2hex($bytes);return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
}
function gallery_json(mixed $data, int $status=200): never {
    http_response_code($status);header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok'=>$status<400,'data'=>$status<400?$data:null,'error'=>$status>=400?$data:null],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;
}
function gallery_input(): array {
    $body=file_get_contents('php://input',false,null,0,131073);
    if(strlen($body)>131072)throw new AppException('GALLERY_INPUT','請求內容過大');
    try{$value=json_decode($body,true,32,JSON_THROW_ON_ERROR);}catch(Throwable){throw new AppException('GALLERY_INPUT','請求格式不正確');}
    if(!is_array($value))throw new AppException('GALLERY_INPUT','請求格式不正確');
    return $value;
}
function gallery_post(): void {
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')gallery_json('此操作須使用POST',405);
    $token=$_SERVER['HTTP_X_CSRF_TOKEN']??$_POST['csrf']??'';
    if(!is_string($token)||empty($_SESSION['csrf'])||!hash_equals($_SESSION['csrf'],$token))gallery_json('頁面已過期，請重新整理',403);
}
function gallery_api(callable $callback): never {
    try { gallery_enabled();$callback(); }
    catch(AppException $e){gallery_json($e->getMessage(),match($e->category){'GALLERY_LOGIN'=>401,'GALLERY_DENIED'=>404,'GALLERY_WRITE_DISABLED'=>503,default=>400});}
    catch(Throwable $e){wedding_log('GALLERY_WEB',$e);gallery_json('相簿暫時無法使用，請稍後再試',503);}
    exit;
}
function gallery_escape(mixed $value): string {return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function gallery_storage(): GalleryR2 { static $storage;return $storage??=new GalleryR2(gallery_config()); }
function gallery_album_row(string $id, int $weddingId, bool $lock=false): array {
    $query=getDB()->prepare('SELECT * FROM gallery_albums WHERE id=? AND wedding_id=?'.($lock?' FOR UPDATE':''));
    $query->execute([gallery_id($id),$weddingId]);$row=$query->fetch();
    if(!$row)throw new AppException('GALLERY_DENIED','找不到可使用的相簿');return $row;
}
// GA51: "AA-20261206-0001.jpg" once the album has a code and the photo has a number and a name date; until the
// background pass has read the shooting date, the original file name is shown.
function gallery_photo_name(array $p, ?string $code): string {
    if(!$code||empty($p['photo_no'])||empty($p['name_date']))return (string)$p['original_name'];
    $ext=['image/png'=>'png','image/webp'=>'webp'][$p['mime_type']??'']??'jpg';
    return sprintf('%s-%s-%04d.%s',$code,str_replace('-','',substr((string)$p['name_date'],0,10)),(int)$p['photo_no'],$ext);
}
// GA51: the admin page also needs the original name and where the name date comes from (settings dialog).
function gallery_photo_admin(array $row, ?string $code): array {
    return gallery_photo_public($row,$code)+['original_name'=>$row['original_name'],'taken_at'=>$row['taken_at'],'name_date'=>$row['name_date'],
        'name_date_source'=>$row['name_date_source'],'upload_date'=>substr((string)$row['created_at'],0,10),'photo_no'=>$row['photo_no']===null?null:(int)$row['photo_no'],'name_ext'=>['image/png'=>'png','image/webp'=>'webp'][$row['mime_type']]??'jpg'];
}
function gallery_photo_public(array $row, ?string $code=null): array {
    return ['id'=>$row['id'],'name'=>gallery_photo_name($row,$code),'width'=>(int)$row['preview_width'],'height'=>(int)$row['preview_height'],
        'thumbnail'=>gallery_storage()->signedRead($row['thumbnail_key'],300),'status'=>$row['status'],'order'=>(int)$row['sort_order']];
}
