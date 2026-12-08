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
    $q = $db->prepare('SELECT COALESCE(SUM(received_boxes),0) AS boxes,COUNT(CASE WHEN received_boxes>0 THEN 1 END) AS received_groups FROM cake_allocations WHERE wedding_id=?'); $q->execute([$wid]); $rc = $q->fetch(); $received = (int)$rc['boxes'];
    // G22R1: outstanding is per group (planned - received, over-receipts count 0 and never offset other groups).
    // UNSIGNED columns are cast before subtracting so MySQL/TiDB never raises an out-of-range error.
    $q = $db->prepare('SELECT COUNT(CASE WHEN COALESCE(a.planned_boxes,0)>COALESCE(a.received_boxes,0) THEN 1 END) AS un_groups,
        COALESCE(SUM(CASE WHEN COALESCE(a.planned_boxes,0)>COALESCE(a.received_boxes,0) THEN CAST(a.planned_boxes AS SIGNED)-CAST(COALESCE(a.received_boxes,0) AS SIGNED) END),0) AS un_boxes
        FROM guests g LEFT JOIN cake_allocations a ON a.wedding_id=g.wedding_id AND a.guest_id=g.id WHERE g.wedding_id=?');
    $q->execute([$wid]); $o = $q->fetch(); $total=(int)$s['total_boxes'];
    // G22R4: 應發放總數 per group = max(planned, received), so an over-receipt raises it (27組27盒 + one extra → 27組28盒).
    // It always equals received + outstanding; removed guests count by their receipt only.
    $q = $db->prepare('SELECT COUNT(*) FROM cake_allocations a LEFT JOIN guests g ON g.id=a.guest_id AND g.wedding_id=a.wedding_id WHERE a.wedding_id=? AND ((g.id IS NOT NULL AND a.planned_boxes>=1) OR a.received_boxes>=1)');
    $q->execute([$wid]); $issueGroups=(int)$q->fetchColumn();
    // G23: manually added (non-guest) recipients count in every figure the same way as guest groups.
    $q = $db->prepare('SELECT COUNT(*) AS x_total,COUNT(planned_boxes) AS x_set,COALESCE(SUM(planned_boxes),0) AS x_planned,COALESCE(SUM(received_boxes),0) AS x_received,
        COUNT(CASE WHEN received_boxes>0 THEN 1 END) AS x_received_groups,COUNT(CASE WHEN COALESCE(planned_boxes,0)>COALESCE(received_boxes,0) THEN 1 END) AS x_un_groups,
        COALESCE(SUM(CASE WHEN COALESCE(planned_boxes,0)>COALESCE(received_boxes,0) THEN CAST(planned_boxes AS SIGNED)-CAST(COALESCE(received_boxes,0) AS SIGNED) END),0) AS x_un_boxes,
        COUNT(CASE WHEN planned_boxes>=1 OR received_boxes>=1 THEN 1 END) AS x_issue_groups FROM cake_extras WHERE wedding_id=?');
    $q->execute([$wid]); $x = $q->fetch();
    $received += (int)$x['x_received']; $unGroups=(int)$o['un_groups']+(int)$x['x_un_groups']; $unBoxes=(int)$o['un_boxes']+(int)$x['x_un_boxes'];
    $issueGroups += (int)$x['x_issue_groups']; $issueBoxes=$received+$unBoxes;
    $set=(int)$n['groups_set']+(int)$x['x_set']; $planned=(int)$n['planned']+(int)$x['x_planned'];
    return ['total_boxes'=>$total,'stock_version'=>(int)$s['version'],
        'groups_set'=>$set,'groups_unset'=>(int)$n['groups_total']-(int)$n['groups_set']+(int)$x['x_total']-(int)$x['x_set'],
        'planned_boxes'=>$planned,'expected_remaining'=>$total-$planned,
        'received_boxes'=>$received,'remaining_boxes'=>$total-$received,
        'issue_groups'=>$issueGroups,'issue_boxes'=>$issueBoxes,'received_groups'=>(int)$rc['received_groups']+(int)$x['x_received_groups'],
        'unreceived_groups'=>$unGroups,'unreceived_boxes'=>$unBoxes,'remaining_total'=>$total-$issueBoxes,
        'extra_groups'=>(int)$x['x_total']];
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
    foreach(cake_extra_rows($db,$wid) as $r) $rows[]=$r;
    return $rows;
}
// G23: manually added recipients (not guests). Shown with negative ids so they never collide with guest ids.
const CAKE_EXTRA_SIDE = 'extra';
function cake_extra_shape(array $e): array {
    return cake_cast(['id'=>-(int)$e['id'],'name'=>$e['name'],'relation'=>$e['role']!==''?$e['role']:'手動加入','role'=>$e['role'],'relation_type_id'=>null,
        'checked_in'=>0,'checked_in_at'=>null,'table_name'=>null,'planned_boxes'=>$e['planned_boxes'],'received_boxes'=>$e['received_boxes'],
        'cake_note'=>$e['note'],'version'=>$e['version'],'archived'=>false,'extra'=>true,'_side'=>CAKE_EXTRA_SIDE,'_relation'=>'']);
}
function cake_extra_rows(PDO $db, int $wid): array {
    $q=$db->prepare('SELECT id,name,role,planned_boxes,received_boxes,note,version FROM cake_extras WHERE wedding_id=? ORDER BY name,id');$q->execute([$wid]);
    return array_map('cake_extra_shape',$q->fetchAll());
}
function cake_extra(PDO $db, int $wid, int $id, bool $lock = false): array {
    $q=$db->prepare('SELECT * FROM cake_extras WHERE wedding_id=? AND id=?'.($lock?' FOR UPDATE':''));$q->execute([$wid,$id]);
    $e=$q->fetch(); if(!$e) throw new CakeError('找不到這位手動加入的對象',404);
    foreach(['id','version'] as $k)$e[$k]=(int)$e[$k]; foreach(['planned_boxes','received_boxes'] as $k)$e[$k]=$e[$k]===null?null:(int)$e[$k];
    return $e;
}
function cake_history(PDO $db,int $wid,?int $gid,string|array|null $action=null): array {
    if(is_array($action)){$out=[];foreach($action as $a)$out=array_merge($out,cake_history($db,$wid,$gid,$a));usort($out,fn($x,$y)=>(int)$y['id']<=>(int)$x['id']);return $out;}
    // G22: guest-less logs hold both stock totals and relation rules; callers pick one kind.
    $q=$db->prepare('SELECT id,guest_name,actor_name,action,old_value,new_value,reason,source,created_at FROM cake_logs WHERE wedding_id=? AND guest_id '.($gid===null?'IS NULL':'= ?').($action===null?'':' AND action=?').' ORDER BY id DESC');
    $args=$gid===null?[$wid]:[$wid,$gid]; if($action!==null)$args[]=$action;
    $q->execute($args); return $q->fetchAll();
}
function cake_can_edit(): bool { return (isAdmin()||hasPermission('cakes'))&&hasEditPermission(); }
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
// G22 relation rules: whos_id 0 = unclassified. Rules for deleted relations are ignored.
function cake_rule_map(PDO $db, int $wid): array {
    $q=$db->prepare('SELECT r.whos_id,r.boxes FROM cake_relation_defaults r LEFT JOIN whos w ON w.id=r.whos_id WHERE r.wedding_id=? AND (r.whos_id=0 OR w.id IS NOT NULL)');
    $q->execute([$wid]); $map=[];
    foreach($q->fetchAll() as $r) $map[(int)$r['whos_id']]=(int)$r['boxes'];
    return $map;
}
function cake_whos_index(PDO $db): array {
    $idx=[]; foreach($db->query('SELECT id,main_id,types FROM whos')->fetchAll() as $w) $idx[(int)$w['id']]=['main'=>(int)$w['main_id'],'label'=>(string)$w['types']];
    return $idx;
}
function cake_relation_label(array $idx, int $id): string {
    if ($id===0||!isset($idx[$id])) return '未分類';
    $w=$idx[$id]; return $w['main']>0&&isset($idx[$w['main']]) ? $idx[$w['main']]['label'].'－'.$w['label'] : $w['label'];
}
// Priority: own relation (second or first level) > its first level > unclassified rule > system default.
function cake_rule_for(array $map, array $idx, ?int $relationTypeId): array {
    $id=$relationTypeId&&isset($idx[$relationTypeId]) ? $relationTypeId : 0;
    if ($id>0) {
        if (isset($map[$id])) return ['boxes'=>$map[$id],'from'=>cake_relation_label($idx,$id)];
        $top=$idx[$id]['main'];
        if ($top>0&&isset($idx[$top])&&isset($map[$top])) return ['boxes'=>$map[$top],'from'=>$idx[$top]['label']];
        if ($top>0&&!isset($idx[$top])) $id=0; // orphaned second level counts as unclassified
        else return ['boxes'=>CAKE_DEFAULT_PLANNED_BOXES,'from'=>'系統預設'];
    }
    if (isset($map[0])) return ['boxes'=>$map[0],'from'=>'未分類'];
    return ['boxes'=>CAKE_DEFAULT_PLANNED_BOXES,'from'=>'系統預設'];
}
// Effective default for every relation id (string keys; '0' = unclassified) for preview screens.
function cake_rule_effective(PDO $db, int $wid): array {
    $map=cake_rule_map($db,$wid); $idx=cake_whos_index($db); $out=['0'=>cake_rule_for($map,$idx,null)];
    foreach(array_keys($idx) as $id) $out[(string)$id]=cake_rule_for($map,$idx,$id);
    return $out;
}
function cake_rules_view(PDO $db, int $wid): array {
    $map=cake_rule_map($db,$wid); $tree=[];
    foreach(admin_list_options($db) as $o){
        $id=$o['id']==='unclassified'?0:(int)$o['id'];
        $children=array_map(static fn($c)=>['id'=>$c['id'],'label'=>$c['label'],'boxes'=>$map[(int)$c['id']]??null],$o['children']);
        $tree[]=['id'=>(string)$id,'label'=>$o['label'],'boxes'=>$map[$id]??null,'children'=>$children];
    }
    $snapshot=[]; foreach($map as $k=>$v) $snapshot[(string)$k]=$v; ksort($snapshot,SORT_STRING);
    return ['tree'=>$tree,'snapshot'=>(object)$snapshot,'effective'=>cake_rule_effective($db,$wid)];
}
// $boxes null = follow relation rule (source default); an explicit value comes from the add-guest form (source guests).
function cake_default_for_new_guest(PDO $db, int $wid, int $id, ?array $actor = null, ?int $boxes = null, string $source = 'guests'): void {
    if (!$db->inTransaction()) throw new LogicException('Guest and default allocation must share a transaction');
    $q = $db->prepare('SELECT id,name,relation,relation_type_id FROM guests WHERE wedding_id=? AND id=?');
    $q->execute([$wid, $id]);
    $g = $q->fetch();
    if (!$g) throw new LogicException('New guest not found');
    if ($boxes === null) {
        $rule=cake_rule_for(cake_rule_map($db,$wid),cake_whos_index($db),$g['relation_type_id']===null?null:(int)$g['relation_type_id']);
        $n=$rule['boxes']; $source='default'; $reason=$rule['from']==='系統預設'?'':'依關係預設盒數：'.$rule['from'];
    } else { $n=$boxes; $reason=$source==='import'?'匯入時設定':'新增賓客時設定'; }
    // Plain INSERT deliberately rejects reuse: this helper belongs only at successful creation sites.
    $db->prepare("INSERT INTO cake_allocations(wedding_id,guest_id,guest_name,relation_snapshot,planned_boxes,received_boxes,note,version,updated_at) VALUES(?,?,?,?,?,NULL,'',1,NOW())")
       ->execute([$wid,$id,$g['name'],$g['relation'],$n]);
    cake_audit($db,$wid,$g,$actor ?? ['id'=>0,'name'=>'系統預設'],'plan',null,$n,$source,$reason);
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
        if(in_array($action,['stock','plan','batch','rules','receive_fix','receive_first','extra_add','extra_edit','extra_receive','extra_delete'],true)) {
            if(!cake_can_edit()) throw new CakeError('沒有喜餅設定的編輯權限',403);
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
            // G22: overwrite = every listed group; fill = only unset groups (G21 behaviour, still the default for old clients).
            $mode=$action==='batch'?($b['mode']??'fill'):'one';if(!in_array($mode,['one','fill','overwrite'],true))throw new CakeError('批次模式不正確');
            $reason=$action==='batch'?cake_text($b['reason']??'',100):'';$changed=0;
            $seen=[];foreach($items as $it){if(!is_array($it))throw new CakeError('名單格式不正確');$id=cake_number($it['id']??null);if(isset($seen[$id]))throw new CakeError('名單重複');$seen[$id]=true;
                $g=cake_guest($db,$wid,$id,true);cake_conflict($g,cake_number($it['version']??null));
                if($mode==='fill'&&$g['planned_boxes']!==null)continue;
                // Groups with a recorded receipt must be confirmed in the receipt drawer before a batch may change them.
                if($action==='batch'&&$g['received_boxes']!==null&&$g['planned_boxes']!==$n&&($it['confirmed']??false)!==true)throw new CakeError('「'.$g['name'].'」已有實際領取紀錄，請先確認領取紀錄再送出',409);
                $newNote=$note??$g['cake_note'];
                if($g['planned_boxes']!==$n||$g['cake_note']!==$newNote){$changed++;cake_audit($db,$wid,$g,$u,'plan',$g['planned_boxes'],$n,$action==='batch'?'batch':'cakes',$reason);
                    cake_audit($db,$wid,$g,$u,'note',$g['cake_note'],$newNote,'cakes');cake_store($db,$wid,$g,$n,$g['received_boxes'],$newNote);}
            }
        } elseif($action==='receive_fix') {
            // G22: correct an existing receipt from the cake page; recording a first receipt stays with check-in.
            $id=cake_number($b['id']??null);$g=cake_guest($db,$wid,$id,true);$n=cake_number($b['received_boxes']??null);$v=cake_number($b['version']??null);$reason=cake_text($b['reason']??'');
            if($g['received_boxes']===null)throw new CakeError('這組還沒有實際領取紀錄，請由現場報到登記',409);
            if($g['received_boxes']!==$n){cake_conflict($g,$v);cake_audit($db,$wid,$g,$u,'receive',$g['received_boxes'],$n,'cakes_fix',$reason);
                cake_store($db,$wid,$g,$g['planned_boxes'],$n,$g['cake_note']);$changed=1;}
        } elseif($action==='receive_first') {
            // G39（2026-12-07）：喜餅頁登記第一次領取（婉拒、未到場改送等）；只記錄喜餅，不變更報到狀態。已有領取紀錄時改用 receive_fix 更正。
            $id=cake_number($b['id']??null);$g=cake_guest($db,$wid,$id,true);$n=cake_number($b['received_boxes']??null);$v=cake_number($b['version']??null);$reason=cake_text($b['reason']??'');
            if($g['received_boxes']!==null)throw new CakeError('這組已經有領取紀錄，請重新開啟後由「查看領取紀錄」更正',409);
            cake_conflict($g,$v);cake_audit($db,$wid,$g,$u,'receive',null,$n,'cakes_receive',$reason);
            cake_store($db,$wid,$g,$g['planned_boxes'],$n,$g['cake_note']);$changed=1;
        } elseif($action==='rules') {
            $rules=$b['rules']??null;$before=$b['before']??null;
            if(!is_array($rules)||!is_array($before)||count($rules)>2000)throw new CakeError('規則格式不正確');
            $q=$db->prepare('SELECT whos_id,boxes FROM cake_relation_defaults WHERE wedding_id=? FOR UPDATE');$q->execute([$wid]);
            $current=[];foreach($q->fetchAll() as $r)$current[(int)$r['whos_id']]=(int)$r['boxes'];
            $seenBefore=[];foreach($before as $k=>$v)$seenBefore[cake_number((string)$k)]=cake_number($v);
            $live=$current;$idx=cake_whos_index($db);foreach(array_keys($live) as $k)if($k!==0&&!isset($idx[$k]))unset($live[$k]);
            ksort($live);ksort($seenBefore);if($live!==$seenBefore)throw new CakeError('關係預設盒數已由其他人修改，請重新開啟後再儲存',409);
            $put=$db->prepare('INSERT INTO cake_relation_defaults(wedding_id,whos_id,boxes,updated_at) VALUES(?,?,?,NOW()) ON DUPLICATE KEY UPDATE boxes=VALUES(boxes),updated_at=NOW()');
            $del=$db->prepare('DELETE FROM cake_relation_defaults WHERE wedding_id=? AND whos_id=?');$changed=0;
            foreach($rules as $k=>$v){$k=cake_number((string)$k);if($k!==0&&!isset($idx[$k]))throw new CakeError('關係分類已不存在，請重新開啟後再儲存',409);
                $n=($v===null||$v==='')?null:cake_number(is_int($v)?$v:(string)$v);$old=$live[$k]??null;if($old===$n)continue;
                if($n===null)$del->execute([$wid,$k]);else $put->execute([$wid,$k,$n]);$changed++;
                cake_audit($db,$wid,null,$u,'rule',$old,$n,'cakes','關係：'.cake_relation_label($idx,$k));}
            // Rows for relations later deleted in the relation settings stay in the table but never apply (cake_rule_map).
        } elseif($action==='undo_checkin') {
            // G22R2: check-in and cake receipt are one act, so undoing the check-in also clears the receipt (audited; stock is restored).
            $id=cake_number($b['id']??null);$g=cake_guest($db,$wid,$id,true);
            if((int)$g['checked_in']!==1)throw new CakeError('此賓客目前沒有報到紀錄',409);
            if($g['received_boxes']!==null){cake_audit($db,$wid,$g,$u,'receive',$g['received_boxes'],null,'undo','取消報到，一併清除領取');cake_store($db,$wid,$g,$g['planned_boxes'],null,$g['cake_note']);}
            $db->prepare('UPDATE guests SET checked_in=0,checked_in_at=NULL WHERE wedding_id=? AND id=?')->execute([$wid,$id]);$changed=1;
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
        } elseif($action==='extra_add'||$action==='extra_edit') {
            // G23: non-guest recipient (e.g. the MC). Audit rows use guest_id = -id so each one keeps its own history.
            $name=cake_text($b['name']??'',50);if($name==='')throw new CakeError('請輸入姓名');$role=cake_text($b['role']??'',30);
            $n=cake_number($b['planned_boxes']??null);$note=cake_text($b['note']??'');
            if($action==='extra_add'){
                $db->prepare('INSERT INTO cake_extras(wedding_id,name,role,planned_boxes,received_boxes,note,version,created_at,updated_at) VALUES(?,?,?,?,NULL,?,1,NOW(),NOW())')->execute([$wid,$name,$role,$n,$note]);
                $id=(int)$db->lastInsertId();$g=['id'=>-$id,'name'=>$name];cake_audit($db,$wid,$g,$u,'plan',null,$n,'extra','手動加入'.($role!==''?'：'.$role:''));
                if($note!=='')cake_audit($db,$wid,$g,$u,'note','',$note,'extra');$changed=1;
            } else {
                $id=cake_number($b['id']??null);$e=cake_extra($db,$wid,$id,true);cake_conflict($e,cake_number($b['version']??null));$g=['id'=>-$id,'name'=>$name];
                if($e['name']!==$name||$e['role']!==$role)cake_audit($db,$wid,$g,$u,'extra_info',$e['name'].($e['role']!==''?'（'.$e['role'].'）':''),$name.($role!==''?'（'.$role.'）':''),'extra');
                cake_audit($db,$wid,$g,$u,'plan',$e['planned_boxes'],$n,'extra');cake_audit($db,$wid,$g,$u,'note',$e['note'],$note,'extra');
                $changed=($e['name']!==$name||$e['role']!==$role||$e['planned_boxes']!==$n||$e['note']!==$note)?1:0;
                if($changed)$db->prepare('UPDATE cake_extras SET name=?,role=?,planned_boxes=?,note=?,version=version+1,updated_at=NOW() WHERE wedding_id=? AND id=?')->execute([$name,$role,$n,$note,$wid,$id]);
            }
        } elseif($action==='extra_receive') {
            $id=cake_number($b['id']??null);$e=cake_extra($db,$wid,$id,true);$n=cake_number($b['received_boxes']??null);$reason=cake_text($b['reason']??'');$changed=0;
            if($e['received_boxes']!==$n){cake_conflict($e,cake_number($b['version']??null));cake_audit($db,$wid,['id'=>-$id,'name'=>$e['name']],$u,'receive',$e['received_boxes'],$n,'extra',$reason);
                $db->prepare('UPDATE cake_extras SET received_boxes=?,version=version+1,updated_at=NOW() WHERE wedding_id=? AND id=?')->execute([$n,$wid,$id]);$changed=1;}
        } elseif($action==='extra_delete') {
            // Deleting restores its boxes to the remaining count (user decision); the removal itself stays in the stock history.
            $id=cake_number($b['id']??null);$e=cake_extra($db,$wid,$id,true);cake_conflict($e,cake_number($b['version']??null));
            cake_audit($db,$wid,null,$u,'extra_delete',['name'=>$e['name'],'role'=>$e['role'],'planned'=>$e['planned_boxes'],'received'=>$e['received_boxes']],null,'extra','刪除手動加入：'.$e['name'].($e['role']!==''?'（'.$e['role'].'）':''));
            $db->prepare('DELETE FROM cake_extras WHERE wedding_id=? AND id=?')->execute([$wid,$id]);$changed=1;
        } else throw new CakeError('未知操作');
        $db->commit(); return ['stats'=>cake_stats($db,$wid),'notify'=>$notify,'changed'=>$changed??null];
    } catch(Throwable $e) {if($db->inTransaction())$db->rollBack();throw $e;}
}
