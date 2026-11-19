<?php
// G21: one cumulative allocation per wedding/guest; append-only server-authored audit.
require_once __DIR__ . '/admin_lists.php';
class CakeError extends RuntimeException {
    public function __construct(string $message, public int $status = 400) { parent::__construct($message); }
}
function cake_number(mixed $n, bool $nullable = false): ?int {
    if ($nullable && $n === null) return null;
    if (!(is_int($n) || (is_string($n) && preg_match('/^(0|[1-9][0-9]*)$/D', $n)))) throw new CakeError('盒數與版本須為非負整數');
    if ($n < 0 || $n > 2147483647) throw new CakeError('數量超出可儲存範圍');
    return (int)$n;
}
function cake_text(mixed $n, int $max = 200): string {
    if (!is_string($n)) throw new CakeError('文字欄位格式不正確');
    $n = trim($n);
    if (mb_strlen($n) > $max) throw new CakeError('文字內容過長');
    return $n;
}
function cake_cast(array $r): array {
    foreach (['id','version','checked_in','headcount','head_table_count'] as $key) if (isset($r[$key])) $r[$key] = (int)$r[$key];
    foreach (['planned_boxes','received_boxes'] as $key) $r[$key] = isset($r[$key]) ? (int)$r[$key] : null;
    $r['version'] = (int)($r['version'] ?? 0);
    return $r;
}
function cake_stats(PDO $db, int $wid): array {
    $q = $db->prepare('SELECT total_boxes,version FROM cake_settings WHERE wedding_id=?'); $q->execute([$wid]);
    $s = $q->fetch() ?: ['total_boxes'=>0,'version'=>0];
    $q = $db->prepare('SELECT COUNT(*) AS groups_total,COUNT(a.planned_boxes) AS groups_set,COALESCE(SUM(a.planned_boxes),0) AS planned FROM guests g LEFT JOIN cake_allocations a ON a.wedding_id=g.wedding_id AND a.guest_id=g.id WHERE g.wedding_id=?');
    $q->execute([$wid]); $n = $q->fetch();
    $q = $db->prepare('SELECT COALESCE(SUM(received_boxes),0) FROM cake_allocations WHERE wedding_id=?'); $q->execute([$wid]); $received = (int)$q->fetchColumn();
    return ['total_boxes'=>(int)$s['total_boxes'],'stock_version'=>(int)$s['version'],
        'groups_set'=>(int)$n['groups_set'],'groups_unset'=>(int)$n['groups_total']-(int)$n['groups_set'],
        'planned_boxes'=>(int)$n['planned'],'expected_remaining'=>(int)$s['total_boxes']-(int)$n['planned'],
        'received_boxes'=>$received,'remaining_boxes'=>(int)$s['total_boxes']-$received];
}
function cake_guest(PDO $db, int $wid, int $id, bool $lock = false): array {
    $q = $db->prepare('SELECT * FROM guests WHERE wedding_id=? AND id=?'.($lock?' FOR UPDATE':'')); $q->execute([$wid,$id]);
    $g = $q->fetch(); if (!$g) throw new CakeError('找不到這位賓客',404);
    $q = $db->prepare('SELECT planned_boxes,received_boxes,note AS cake_note,version FROM cake_allocations WHERE wedding_id=? AND guest_id=?'.($lock?' FOR UPDATE':'')); $q->execute([$wid,$id]);
    $a = $q->fetch() ?: ['planned_boxes'=>null,'received_boxes'=>null,'cake_note'=>'','version'=>0];
    $q = $db->prepare('SELECT name FROM tables_setup WHERE wedding_id=? AND id=?'); $q->execute([$wid,$g['table_id']]);
    return cake_cast(array_merge($g,$a,['table_name'=>$q->fetchColumn() ?: null]));
}
function cake_rows(PDO $db, int $wid): array {
    $q = $db->prepare("SELECT g.id,g.name,g.relation,g.relation_type_id,g.checked_in,g.checked_in_at,t.name AS table_name,
        a.planned_boxes,a.received_boxes,COALESCE(a.note,'') AS cake_note,COALESCE(a.version,0) AS version,
        leaf.types AS leaf_types,leaf.main_id AS leaf_main,top.types AS top_types
        FROM guests g LEFT JOIN cake_allocations a ON a.wedding_id=g.wedding_id AND a.guest_id=g.id
        LEFT JOIN tables_setup t ON t.wedding_id=g.wedding_id AND t.id=g.table_id
        LEFT JOIN whos leaf ON leaf.id=g.relation_type_id LEFT JOIN whos top ON top.id=leaf.main_id
        WHERE g.wedding_id=? ORDER BY g.name,g.id"); $q->execute([$wid]); $rows=[];
    foreach ($q->fetchAll() as $r) {
        [$r['_side'],$r['_relation']]=admin_list_classify($r);
        unset($r['leaf_types'],$r['leaf_main'],$r['top_types']); $r['archived']=false; $rows[]=cake_cast($r);
    }
    // Deleted/merged guests' actual receipts remain visible and counted; never silently restock.
    $q=$db->prepare("SELECT a.guest_id AS id,a.guest_name AS name,a.relation_snapshot AS relation,NULL AS planned_boxes,a.received_boxes,a.note AS cake_note,a.version
        FROM cake_allocations a LEFT JOIN guests g ON g.id=a.guest_id AND g.wedding_id=a.wedding_id
        WHERE a.wedding_id=? AND g.id IS NULL AND a.received_boxes IS NOT NULL ORDER BY a.guest_id");$q->execute([$wid]);
    foreach($q->fetchAll() as $r){$r['archived']=true;$r['_side']='unclassified';$r['_relation']='';$r['checked_in']=0;$r['checked_in_at']=null;$rows[]=cake_cast($r);}
    return $rows;
}
function cake_history(PDO $db,int $wid,?int $gid): array {
    $q=$db->prepare('SELECT id,guest_name,actor_name,action,old_value,new_value,reason,source,created_at FROM cake_logs WHERE wedding_id=? AND guest_id '.($gid===null?'IS NULL':'= ?').' ORDER BY id DESC');
    $q->execute($gid===null?[$wid]:[$wid,$gid]); return $q->fetchAll();
}
function cake_audit(PDO $db,int $wid,?array $g,array $u,string $action,mixed $before,mixed $after,string $source,string $reason=''): void {
    if ($before === $after) return;
    $db->prepare('INSERT INTO cake_logs(wedding_id,guest_id,guest_name,user_id,actor_name,action,old_value,new_value,reason,source,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,NOW())')
       ->execute([$wid,$g['id']??null,$g['name']??null,$u['id'],$u['name'],$action,json_encode($before,JSON_UNESCAPED_UNICODE),json_encode($after,JSON_UNESCAPED_UNICODE),$reason,$source]);
}
function cake_store(PDO $db,int $wid,array $g,?int $planned,?int $received,string $note): void {
    $db->prepare('INSERT INTO cake_allocations(wedding_id,guest_id,guest_name,relation_snapshot,planned_boxes,received_boxes,note,version,updated_at)
        VALUES(?,?,?,?,?,?,?,1,NOW()) ON DUPLICATE KEY UPDATE guest_name=VALUES(guest_name),relation_snapshot=VALUES(relation_snapshot),planned_boxes=VALUES(planned_boxes),received_boxes=VALUES(received_boxes),note=VALUES(note),version=version+1,updated_at=NOW()')
        ->execute([$wid,$g['id'],$g['name'],$g['relation'],$planned,$received,$note]);
}
// New guest groups only. Existing allocations, including explicit zero, are never backfilled.
const CAKE_DEFAULT_PLANNED_BOXES = 1;
function cake_default_for_new_guest(PDO $db, int $wid, int $id, ?array $actor = null): void {
    if (!$db->inTransaction()) throw new LogicException('Guest and default allocation must share a transaction');
    $q = $db->prepare('SELECT id,name,relation FROM guests WHERE wedding_id=? AND id=?');
    $q->execute([$wid, $id]);
    $g = $q->fetch();
    if (!$g) throw new LogicException('New guest not found');
    // Plain INSERT deliberately rejects reuse: this helper belongs only at successful creation sites.
    $db->prepare("INSERT INTO cake_allocations(wedding_id,guest_id,guest_name,relation_snapshot,planned_boxes,received_boxes,note,version,updated_at) VALUES(?,?,?,?,?,NULL,'',1,NOW())")
       ->execute([$wid,$id,$g['name'],$g['relation'],CAKE_DEFAULT_PLANNED_BOXES]);
    cake_audit($db,$wid,$g,$actor ?? ['id'=>0,'name'=>'系統預設'],'plan',null,CAKE_DEFAULT_PLANNED_BOXES,'default');
}
function cake_conflict(array $g,int $version): void {
    if ($g['version'] !== $version) throw new CakeError('資料已由其他人更新，請重新開啟後核對再儲存',409);
}
function cake_write(PDO $db,int $wid,array $b,string $action): array {
    $notify=null; $db->beginTransaction();
    try {
        $u=wedding_lock_current_user($db); if(!$u) throw new CakeError('登入已失效，請重新登入',401);
        $db->prepare('INSERT IGNORE INTO cake_settings(wedding_id) VALUES(?)')->execute([$wid]);
        $q=$db->prepare('SELECT * FROM cake_settings WHERE wedding_id=? FOR UPDATE');$q->execute([$wid]);$stock=$q->fetch();
        if(in_array($action,['stock','plan','batch'],true)) {
            if(!(isAdmin()||hasPermission('cakes'))||!hasEditPermission()) throw new CakeError('沒有喜餅設定的編輯權限',403);
        } elseif(!hasPermission('checkin')) throw new CakeError('沒有報到權限',403);
        if($action==='stock') {
            $n=cake_number($b['total_boxes']??null);$v=cake_number($b['version']??null);$reason=cake_text($b['reason']??'');
            if((int)$stock['total_boxes']!==$n){if((int)$stock['version']!==$v)throw new CakeError('喜餅總數已變更，請重新核對',409);
                cake_audit($db,$wid,null,$u,'stock',(int)$stock['total_boxes'],$n,'cakes',$reason);
                $db->prepare('UPDATE cake_settings SET total_boxes=?,version=version+1 WHERE wedding_id=?')->execute([$n,$wid]);}
        } elseif($action==='plan'||$action==='batch') {
            $items=$action==='batch'?($b['items']??null):[['id'=>$b['id']??null,'version'=>$b['version']??null]];
            if(!is_array($items)||!$items||count($items)>1000)throw new CakeError('請選擇要設定的賓客');
            $n=cake_number($b['planned_boxes']??null,$action==='plan');$note=$action==='plan'?cake_text($b['note']??''):null;
            $seen=[];foreach($items as $it){if(!is_array($it))throw new CakeError('名單格式不正確');$id=cake_number($it['id']??null);if(isset($seen[$id]))throw new CakeError('名單重複');$seen[$id]=true;
                $g=cake_guest($db,$wid,$id,true);cake_conflict($g,cake_number($it['version']??null));
                if($action==='batch'&&$g['planned_boxes']!==null)continue;
                $newNote=$note??$g['cake_note'];
                if($g['planned_boxes']!==$n||$g['cake_note']!==$newNote){cake_audit($db,$wid,$g,$u,'plan',$g['planned_boxes'],$n,$action==='batch'?'batch':'cakes');
                    cake_audit($db,$wid,$g,$u,'note',$g['cake_note'],$newNote,'cakes');cake_store($db,$wid,$g,$n,$g['received_boxes'],$newNote);}
            }
        } elseif(in_array($action,['receive','receive_checkin'],true)) {
            $id=cake_number($b['id']??null);$g=cake_guest($db,$wid,$id,true);$n=cake_number($b['received_boxes']??null);$v=cake_number($b['version']??null);$reason=cake_text($b['reason']??'');
            if($g['received_boxes']!==null&&!hasEditPermission())throw new CakeError('更正領取數量需要編輯權限',403);
            if($action==='receive'&&(int)$g['checked_in']!==1)throw new CakeError('請先完成報到再登記領取',409);
            if($g['received_boxes']!==$n){cake_conflict($g,$v);cake_audit($db,$wid,$g,$u,'receive',$g['received_boxes'],$n,$action==='receive_checkin'?'scan':'checkin',$reason);
                cake_store($db,$wid,$g,$g['planned_boxes'],$n,$g['cake_note']);}
            if($action==='receive_checkin'&&(int)$g['checked_in']!==1){
                $db->prepare('UPDATE guests SET checked_in=1,checked_in_at=NOW() WHERE wedding_id=? AND id=? AND checked_in=0')->execute([$wid,$id]);
                if($g['table_id']===null&&((int)$g['headcount']-(int)$g['head_table_count'])>0)$notify=$g['name'];
            }
        } else throw new CakeError('未知操作');
        $db->commit(); return ['stats'=>cake_stats($db,$wid),'notify'=>$notify];
    } catch(Throwable $e) {if($db->inTransaction())$db->rollBack();throw $e;}
}
