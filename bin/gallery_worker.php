<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/includes/gallery/worker.php';
try{
    if(!env_bool('GALLERY_WORKER_ENABLED',false))exit(0);
    $db=getDB();$writer=new GalleryR2(gallery_writer_config());$once=in_array('--once',$argv,true);
    do{$job=gallery_claim_job($db);if($job)gallery_execute_job($db,$writer,$job);else{gallery_expire_incoming($db,$writer);gallery_expire_archives($db,$writer);if(!$once)sleep(2);}}while(!$once);
}catch(Throwable $e){wedding_log('GALLERY_WORKER_FATAL',$e);fwrite(STDERR,"相簿背景處理停止；請檢查設定與工作狀態\n");exit(1);}
