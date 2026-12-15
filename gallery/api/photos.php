<?php
require dirname(__DIR__,2).'/includes/gallery/auth.php';
gallery_api(function(){
    if($_SERVER['REQUEST_METHOD']!=='GET')gallery_json('請使用GET',405);$member=gallery_member();$album=gallery_allowed_album($_GET['album']??'',$member);
    $limit=min(60,max(1,(int)($_GET['limit']??48)));$values=[$album['id']];$where='';
    if(!empty($_GET['cursor'])){
        $raw=base64_decode(strtr($_GET['cursor'],'-_','+/'),true);$cursor=$raw===false?null:json_decode($raw,true);
        if(!is_array($cursor)||!is_int($cursor[0]??null)||!gallery_uuid($cursor[1]??null))throw new AppException('GALLERY_INPUT','分頁代碼不正確');
        $where=' AND (sort_order>? OR (sort_order=? AND id>?))';array_push($values,$cursor[0],$cursor[0],$cursor[1]);
    }
    $query=getDB()->prepare("SELECT * FROM gallery_photos WHERE album_id=? AND status='ready'$where ORDER BY sort_order,id LIMIT ".($limit+1));$query->execute($values);$rows=$query->fetchAll();$hasMore=count($rows)>$limit;if($hasMore)array_pop($rows);$last=end($rows);
    $next=$hasMore?rtrim(strtr(base64_encode(json_encode([(int)$last['sort_order'],$last['id']])),'+/','-_'),'='):null;
    gallery_json(['album'=>['id'=>$album['id'],'title'=>$album['title'],'can_download'=>(bool)$album['can_download']], 'photos'=>array_map(fn($r)=>gallery_photo_public($r,$album['code']),$rows),'next'=>$next]);
});
