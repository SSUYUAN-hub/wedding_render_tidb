<?php
require dirname(__DIR__,2).'/includes/gallery/auth.php';
gallery_api(function(){
    if($_SERVER['REQUEST_METHOD']!=='GET')gallery_json('請使用GET',405);$member=gallery_member();
    gallery_json(['albums'=>gallery_member_albums($member)]);
});
