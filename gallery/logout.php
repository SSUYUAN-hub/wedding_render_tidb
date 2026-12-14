<?php
require dirname(__DIR__).'/includes/gallery/auth.php';
gallery_enabled();gallery_session();gallery_post();$_SESSION=[];
$p=session_get_cookie_params();setcookie(session_name(),'', ['expires'=>time()-3600,'path'=>$p['path'],'secure'=>$p['secure'],'httponly'=>true,'samesite'=>'Lax']);session_destroy();header('Location: /wedding/gallery/login.php');
