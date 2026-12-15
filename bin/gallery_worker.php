<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/includes/gallery/worker.php';
const GALLERY_WORKER_MAX_FAILURES=30; // about 13 minutes of continuous failure
try{
    if(!env_bool('GALLERY_WORKER_ENABLED',false))exit(0);
    $db=getDB();$writer=new GalleryR2(gallery_writer_config());$once=in_array('--once',$argv,true);
    // GA50: a dropped database connection or a storage error no longer stops the worker (which restarts the whole
    // container): log it, reconnect and continue; stop only after GALLERY_WORKER_MAX_FAILURES failures in a row.
    $failures=0;
    do{
        try{
            if($db===null){$db=getDB(true);$writer=new GalleryR2(gallery_writer_config());}
            $job=gallery_claim_job($db);if($job)gallery_execute_job($db,$writer,$job);else{gallery_expire_incoming($db,$writer);gallery_expire_archives($db,$writer);if(gallery_backfill_names($db,$writer)===0&&!$once)sleep(2);}
            $failures=0;
        }catch(Throwable $e){
            if($once||++$failures>=GALLERY_WORKER_MAX_FAILURES)throw $e;
            wedding_log('GALLERY_WORKER_RETRY',$e);
            $db=null;sleep(min(30,2*$failures));
        }
    }while(!$once);
}catch(Throwable $e){wedding_log('GALLERY_WORKER_FATAL',$e);fwrite(STDERR,"相簿背景處理停止；請檢查設定與工作狀態\n");exit(1);}
