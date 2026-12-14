<?php
require_once dirname(__DIR__).'/auth.php';
require_once __DIR__.'/web.php';
function gallery_admin(): void {gallery_enabled();requireLogin();requireAdminApi();}
function gallery_admin_lock(PDO $db): void {
    $user=wedding_lock_current_user($db);
    if(!$user)throw new AppException('GALLERY_LOGIN','登入已失效');
    $query=$db->prepare('SELECT is_locked FROM `groups` WHERE id=? FOR UPDATE');$query->execute([$user['group_id']]);
    if(!(bool)$query->fetchColumn())throw new AppException('GALLERY_DENIED','沒有相簿管理權限');
}
function gallery_text(mixed $value,int $max,bool $empty=false): string {
    if(!is_string($value)||!preg_match('//u',$value)||preg_match('/[\x00-\x1f\x7f]/u',$value)||mb_strlen(trim($value))>$max||(!$empty&&trim($value)===''))throw new AppException('GALLERY_INPUT','文字內容或長度不正確');return trim($value);
}
function gallery_queue(PDO $db,int $wid,string $aid,string $kind,array $payload): string {
    $id=gallery_new_id();$db->prepare('INSERT INTO gallery_jobs(id,wedding_id,album_id,kind,payload,created_by) VALUES(?,?,?,?,?,?)')->execute([$id,$wid,$aid,$kind,json_encode($payload,JSON_UNESCAPED_UNICODE),currentUser()['id']]);return $id;
}
// GA42: lets the admin page swap each "處理中" card for the processed photo and keep refreshing only while work is queued.
function gallery_pending_upload_jobs(PDO $db,string $aid): array {
    $query=$db->prepare("SELECT id FROM gallery_jobs WHERE album_id=? AND kind='upload' AND status IN ('receiving','queued','running')");$query->execute([$aid]);return $query->fetchAll(PDO::FETCH_COLUMN);
}
function gallery_pending_deletes(PDO $db,string $aid): int {
    $query=$db->prepare("SELECT COUNT(*) FROM gallery_jobs WHERE album_id=? AND kind='delete_photo' AND status IN ('queued','running') AND attempts<3");$query->execute([$aid]);return (int)$query->fetchColumn();
}
function gallery_pending_uploads(PDO $db,string $aid): bool {
    $query=$db->prepare("SELECT COUNT(*) FROM gallery_jobs WHERE album_id=? AND kind='upload' AND status IN ('receiving','queued','running')");$query->execute([$aid]);return (int)$query->fetchColumn()>0;
}
