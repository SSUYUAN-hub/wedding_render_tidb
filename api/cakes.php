<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/cakes.php';
requireLogin();$db=getDB();$wid=currentWeddingId();
try {
    if($_SERVER['REQUEST_METHOD']==='GET') {
        if(isset($_GET['detail'])) {
            if(!(isAdmin()||hasPermission('cakes')||hasPermission('checkin')))jsonErr('沒有權限使用此功能',403);
            $id=cake_number($_GET['detail']);
            try{$g=cake_guest($db,$wid,$id);}catch(CakeError $e){if($e->status!==404)throw $e;$g=null;
                foreach(cake_rows($db,$wid) as $row)if($row['id']===$id&&$row['archived']){$g=$row;break;}if(!$g)throw $e;}
            $g=array_intersect_key($g,array_flip(['id','name','relation','table_name','checked_in','checked_in_at','planned_boxes','received_boxes','cake_note','version','archived']));
            jsonOk(['guest'=>$g,'logs'=>cake_history($db,$wid,$id)]);
        }
        if(!(isAdmin()||hasPermission('cakes')))jsonErr('沒有喜餅管理權限',403);
        if(isset($_GET['stock_history']))jsonOk(cake_history($db,$wid,null,'stock'));
        if(isset($_GET['rule_history']))jsonOk(cake_history($db,$wid,null,'rule'));
        if(isset($_GET['rules']))jsonOk(cake_rules_view($db,$wid));
        jsonOk(['rows'=>cake_rows($db,$wid),'stats'=>cake_stats($db,$wid),'options'=>admin_list_options($db)]);
    }
    if($_SERVER['REQUEST_METHOD']!=='POST')jsonErr('無效請求',405);
    verifyCsrf();$b=json_decode(file_get_contents('php://input'),true);if(!is_array($b))jsonErr('請求格式不正確');
    if(!(isAdmin()||hasPermission('cakes')))jsonErr('沒有喜餅管理權限',403);
    $action=$b['action']??'';if(!in_array($action,['stock','plan','batch','rules','receive_fix'],true))jsonErr('未知操作');
    jsonOk(cake_write($db,$wid,$b,$action));
}catch(CakeError $e){if($e->status===401)wedding_reject_login();jsonErr($e->getMessage(),$e->status);}
