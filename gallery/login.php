<?php
require dirname(__DIR__).'/includes/gallery/auth.php';
require dirname(__DIR__).'/includes/rate_limit.php';
gallery_enabled();gallery_session();$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    $token=$_POST['csrf']??'';$account=$_POST['account']??'';$password=$_POST['password']??'';
    if(!is_string($token)||!hash_equals($_SESSION['csrf'],$token))$error='頁面已過期，請重新整理';
    elseif(!is_string($account)||!is_string($password)||strlen($account)>100||strlen($password)>1024||trim($account)===''||$password==='')$error='請填寫帳號與密碼';
    else{
        try{
            $ip=rl_client_ip();$account=trim($account);
            $limit=rl_begin_all([['gallery_login_account',rl_norm($account),10,900,900],['gallery_login_ip',$ip,50,900,900]]);
            if(!$limit['ok']){http_response_code(429);header('Retry-After: '.$limit['retry']);$error='嘗試次數過多，請稍後再試';}
            else{
                $query=getDB()->prepare('SELECT * FROM gallery_members WHERE account=? LIMIT 1');$query->execute([$account]);$row=$query->fetch();
                $valid=password_verify($password,$row['password_hash']??'$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
                rl_finish_all($limit['toks'],!$valid,$valid?['gallery_login_account']:[]);
                if(!$valid||!$row||$row['status']!=='active')$error='帳號或密碼錯誤';
                elseif(!session_regenerate_id(true))$error='登入失敗，請再試一次';
                else{$_SESSION=['gallery_member_id'=>$row['id'],'gallery_fp'=>gallery_member_fingerprint($row),'gallery_last_seen'=>time(),'csrf'=>bin2hex(random_bytes(32))];header('Location: /wedding/gallery/');exit;}
            }
        }catch(Throwable $e){wedding_log('GALLERY_LOGIN',$e);http_response_code(503);$error='系統忙碌，請稍後再試';}
    }
}
?><!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>家庭相簿登入</title><link rel="stylesheet" href="/wedding/assets/css/gallery.css"></head><body class="gallery-page"><main class="gallery-login"><p class="gallery-eyebrow">OUR FAMILY MEMORIES</p><h1>把相聚，好好收藏。</h1><p>登入後，欣賞為你開放的家庭相簿。</p><form method="post"><input type="hidden" name="csrf" value="<?=gallery_escape($_SESSION['csrf'])?>"><label>帳號<input name="account" autocomplete="username" maxlength="100" required></label><label>密碼<input name="password" type="password" autocomplete="current-password" required></label><?php if($error):?><p role="alert" class="gallery-error"><?=gallery_escape($error)?></p><?php endif;?><button type="submit" class="gallery-primary">登入家庭相簿</button></form><p class="gallery-muted">僅限受邀家庭成員，不開放自行註冊。</p></main></body></html>
