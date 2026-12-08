<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/cakes.php';
requireLogin();$db=getDB();$wid=currentWeddingId();
try {
    if($_SERVER['REQUEST_METHOD']==='GET') {
        if(isset($_GET['detail'])) {
            if(!(isAdmin()||hasPermission('cakes')||hasPermission('checkin')))jsonErr('沒有權限使用此功能',403);
            // G23: negative ids are manually added (non-guest) recipients; only the cake page may read them.
            if(is_string($_GET['detail'])&&preg_match('/^-[1-9][0-9]*$/D',$_GET['detail'])){
                if(!(isAdmin()||hasPermission('cakes')))jsonErr('沒有喜餅管理權限',403);
                $xid=cake_number(substr($_GET['detail'],1));$g=cake_extra_shape(cake_extra($db,$wid,$xid));
                $g=array_intersect_key($g,array_flip(['id','name','relation','role','planned_boxes','received_boxes','cake_note','version','extra']));
                jsonOk(['guest'=>$g,'logs'=>cake_history($db,$wid,-$xid)]);
            }
            $id=cake_number($_GET['detail']);
            try{$g=cake_guest($db,$wid,$id);}catch(CakeError $e){if($e->status!==404)throw $e;$g=null;
                foreach(cake_rows($db,$wid) as $row)if($row['id']===$id&&$row['archived']){$g=$row;break;}if(!$g)throw $e;}
            if(!($g['archived']??false)){require_once __DIR__.'/../includes/seat_label.php';$g=seat_label_apply($g,seat_label_lookup($db,$wid));}   // G33：主桌／飯店桌號顯示
            $g=array_intersect_key($g,array_flip(['id','name','relation','table_name','seat_label','seat_pending','checked_in','checked_in_at','planned_boxes','received_boxes','cake_note','version','archived']));
            jsonOk(['guest'=>$g,'logs'=>cake_history($db,$wid,$id)]);
        }
        if(!(isAdmin()||hasPermission('cakes')))jsonErr('沒有喜餅管理權限',403);
        if(isset($_GET['stock_history']))jsonOk(cake_history($db,$wid,null,['stock','extra_delete']));
        if(isset($_GET['rule_history']))jsonOk(cake_history($db,$wid,null,'rule'));
        if(isset($_GET['rules']))jsonOk(cake_rules_view($db,$wid));
        jsonOk(['rows'=>cake_rows($db,$wid),'stats'=>cake_stats($db,$wid),'options'=>array_merge(admin_list_options($db),[['id'=>CAKE_EXTRA_SIDE,'label'=>'手動加入（非賓客）','children'=>[]]])]);
    }
    if($_SERVER['REQUEST_METHOD']!=='POST')jsonErr('無效請求',405);
    verifyCsrf();$b=json_decode(file_get_contents('php://input'),true);if(!is_array($b))jsonErr('請求格式不正確');
    if(!(isAdmin()||hasPermission('cakes')))jsonErr('沒有喜餅管理權限',403);
    $action=$b['action']??'';if(!in_array($action,['stock','plan','batch','rules','receive_fix','receive_first','extra_add','extra_edit','extra_receive','extra_delete'],true))jsonErr('未知操作');
    jsonOk(cake_write($db,$wid,$b,$action));
}catch(CakeError $e){if($e->status===401)wedding_reject_login();jsonErr($e->getMessage(),$e->status);}
