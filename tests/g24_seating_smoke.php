<?php
// G24 actual HTTP/database tests. Local testing only; temporary fixtures are cleaned exactly.
if (PHP_SAPI !== 'cli') exit(2);
require '/var/www/html/wedding/includes/auth.php';
if (APP_ENV !== 'testing' || env_raw('DB_HOST') !== 'wedding-demo-db' || env_raw('DB_NAME') !== 'wedding_demo'
    || (posix_getpwuid(posix_geteuid())['name'] ?? '') !== 'www-data') exit(2);
$db=getDB();$pass=0;$fail=0;
function check24(string $name,bool $ok): void {global $pass,$fail;$ok?$pass++:$fail++;echo ($ok?'PASS ':'FAIL ').$name."\n";}
function fp24(PDO $db): string {
    $all=[];foreach($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t){
        if(!preg_match('/^[a-z_]+$/',$t))throw new RuntimeException('Invalid table');
        $cols=$db->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_COLUMN);
        $sort=implode(',',array_map(fn($c)=>'`'.$c.'`',$cols));
        $all[$t]=$db->query("SELECT * FROM `$t` ORDER BY $sort")->fetchAll(PDO::FETCH_ASSOC);
    }return hash('sha256',json_encode($all));
}
function http24(string $path,?array $client=null,?array $data=null): array {
    $h=[];if($client)$h[]='Cookie: PHPSESSID='.$client['sid'];
    if($data!==null){$h[]='Content-Type: application/json';if(isset($client['csrf']))$h[]='X-CSRF-Token: '.$client['csrf'];}
    $body=(string)@file_get_contents('http://127.0.0.1:8080/wedding/'.$path,false,stream_context_create(['http'=>['method'=>$data===null?'GET':'POST','header'=>implode("\r\n",$h),'content'=>$data===null?'':json_encode($data),'ignore_errors'=>true,'follow_location'=>0,'timeout'=>15]]));
    $status=0;foreach($http_response_header??[] as $line)if(preg_match('#^HTTP/\S+\s+(\d+)#',$line,$m))$status=(int)$m[1];
    return ['status'=>$status,'json'=>json_decode($body,true),'body'=>$body];
}
function session24(array $user): array {
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    session_id(bin2hex(random_bytes(20)));session_start();
    if(!wedding_login_session($user))throw new RuntimeException('Session failed');
    $client=['sid'=>session_id(),'csrf'=>csrfToken()];session_write_close();return $client;
}
$mode=$argv[1]??'test';
if($mode==='browser-clean'){
    $record=json_decode(file_get_contents('/tmp/g24-browser-fixture.json'),true);
    foreach($record['guest_ids'] as $id)$db->prepare('DELETE FROM guests WHERE id=? AND name LIKE ?')->execute([$id,'G24TEST%']);
    foreach($record['table_ids'] as $id)$db->prepare('DELETE FROM tables_setup WHERE id=? AND name LIKE ?')->execute([$id,'G24TEST%']);
    $db->exec('DELETE FROM seating_floorplans WHERE wedding_id=1');
    if($record['mapping'])$db->prepare('INSERT INTO seating_floorplans(id,wedding_id,mapping_json,version) VALUES(?,?,?,?)')->execute(array_values($record['mapping']));
    $db->prepare('DELETE FROM users WHERE id=? AND account=?')->execute([$record['user_id'],$record['account']]);
    @unlink(session_save_path().'/sess_'.$record['client']['sid']);
    check24('browser fixture cleanup restores all rows',fp24($db)===$record['before']);
    @unlink('/tmp/g24-browser-fixture.json');exit($fail?1:0);
}
$before=fp24($db);$saved=$db->query('SELECT id,wedding_id,mapping_json,version FROM seating_floorplans WHERE wedding_id=1')->fetch();
$uids=[];$gids=[];$tids=[];$groupIds=[];$clients=[];
$prefix='G24TEST'.bin2hex(random_bytes(4));
$cleanup=function()use($db,&$uids,&$gids,&$tids,&$groupIds,&$clients,$saved,$before){
    if($db->inTransaction())$db->rollBack();
    foreach($gids as $id)$db->prepare('DELETE FROM guests WHERE id=? AND name LIKE ?')->execute([$id,'G24TEST%']);
    foreach($tids as $id)$db->prepare('DELETE FROM tables_setup WHERE id=? AND name LIKE ?')->execute([$id,'G24TEST%']);
    foreach($uids as $id=>$account)$db->prepare('DELETE FROM users WHERE id=? AND account=?')->execute([$id,$account]);
    foreach($groupIds as $id)$db->prepare('DELETE FROM `groups` WHERE id=? AND name LIKE ?')->execute([$id,'G24TEST%']);
    $db->exec('DELETE FROM seating_floorplans WHERE wedding_id=1');
    if($saved)$db->prepare('INSERT INTO seating_floorplans(id,wedding_id,mapping_json,version) VALUES(?,?,?,?)')->execute(array_values($saved));
    foreach($clients as $c)@unlink(session_save_path().'/sess_'.$c['sid']);
    check24('all original rows restored',fp24($db)===$before);
};
try{
    $locked=(int)$db->query('SELECT id FROM `groups` WHERE is_locked=1 ORDER BY id LIMIT 1')->fetchColumn();
    foreach(['admin'=>['seats'=>true],'staff'=>['seats'=>true],'denied'=>[]] as $role=>$perms){
        if($mode==='browser-start'&&$role!=='admin')continue;
        $group=$locked;
        if($role!=='admin'){$db->prepare('INSERT INTO `groups`(name,is_locked,permissions) VALUES(?,0,?)')->execute([$prefix.$role,json_encode($perms)]);$group=(int)$db->lastInsertId();$groupIds[]=$group;}
        $account=strtolower($prefix.$role);$password=bin2hex(random_bytes(24));
        $db->prepare('INSERT INTO users(account,password,name,email,group_id,role,status) VALUES(?,?,?,?,?,?,?)')->execute([$account,password_hash($password,PASSWORD_DEFAULT),$prefix.$role,$account.'@example.invalid',$group,$role==='admin'?'admin':'staff','active']);
        $id=(int)$db->lastInsertId();$uids[$id]=$account;
        $st=$db->prepare('SELECT * FROM users WHERE id=?');$st->execute([$id]);$clients[$role]=session24($st->fetch());
    }
    foreach([4,2] as $i=>$capacity){$db->prepare('INSERT INTO tables_setup(wedding_id,name,capacity,sort_order) VALUES(1,?,?,?)')->execute([$prefix.'table'.$i,$capacity,9000+$i]);$tids[]=(int)$db->lastInsertId();}
    foreach([['guest',2],['baby',3],['overflow',4]] as [$suffix,$count]){$db->prepare("INSERT INTO guests(wedding_id,name,checkin_token,rsvp_status,headcount,baby_seat,baby_seat_count) VALUES(1,?,?,'confirmed',?,?,?)")->execute([$prefix.$suffix,bin2hex(random_bytes(10)),$count,$suffix==='baby'?1:0,$suffix==='baby'?1:0]);$gids[]=(int)$db->lastInsertId();}
    $head=(int)$db->query('SELECT id FROM tables_setup WHERE wedding_id=1 AND is_head_table=1 LIMIT 1')->fetchColumn();
    if($mode==='browser-start'){
        $db->exec('DELETE FROM seating_floorplans WHERE wedding_id=1');
        $map=[1=>$head,4=>$tids[0],22=>$tids[1]];
        $db->prepare('INSERT INTO seating_floorplans(wedding_id,mapping_json,version) VALUES(1,?,1)')->execute([json_encode($map)]);
        $db->prepare('UPDATE guests SET table_id=? WHERE id=?')->execute([$tids[0],$gids[0]]);
        $record=['before'=>$before,'mapping'=>$saved,'user_id'=>array_key_first($uids),'account'=>reset($uids),'client'=>$clients['admin'],'table_ids'=>$tids,'guest_ids'=>$gids,'guest_name'=>$prefix.'guest'];
        file_put_contents('/tmp/g24-browser-fixture.json',json_encode($record));chmod('/tmp/g24-browser-fixture.json',0600);
        echo "Browser fixture ready; no credentials displayed\n";exit;
    }
    check24('anonymous denied',http24('api/seating_floorplan.php')['status']===401);
    check24('permission denied',http24('api/seating_floorplan.php',$clients['denied'])['status']===403);
    check24('staff can read',http24('api/seating_floorplan.php',$clients['staff'])['status']===200);
    check24('catalog anonymous denied',http24('api/seating_floorplan.php?catalog=1')['status']===401);
    check24('catalog permission denied',http24('api/seating_floorplan.php?catalog=1',$clients['denied'])['status']===403);
    check24('catalog staff denied',http24('api/seating_floorplan.php?catalog=1',$clients['staff'])['status']===403);
    $loaded=http24('api/seating_floorplan.php',$clients['admin'])['json']['data'];$version=(int)$loaded['version'];
    $summaryBefore=http24('api/seats.php?summary=1',$clients['admin'])['json']['data'];
    check24('table summary totals reconcile',(int)$summaryBefore['tables']===(int)$summaryBefore['seated_tables']+(int)$summaryBefore['unseated_tables']);
    check24('guest summary totals reconcile',(int)$summaryBefore['expected']===(int)$summaryBefore['seated']+(int)$summaryBefore['unseated']);
    check24('guest total retains confirmed-only rule',(int)$summaryBefore['expected']===(int)$db->query("SELECT COALESCE(SUM(headcount),0) FROM guests WHERE wedding_id=1 AND rsvp_status='confirmed'")->fetchColumn());
    check24('main fixed seats count as an arranged table',(int)$summaryBefore['seated_tables']>=1);
    $payload=['action'=>'save_mapping','mapping'=>[1=>$head,4=>$tids[0],22=>$tids[1]],'version'=>$version];
    check24('staff cannot modify',http24('api/seating_floorplan.php',$clients['staff'],$payload)['status']===403);
    $no=$clients['admin'];unset($no['csrf']);check24('missing csrf denied',http24('api/seating_floorplan.php',$no,$payload)['status']===403);
    $save=fn($p)=>http24('api/seating_floorplan.php',$clients['admin'],$p);
    check24('duplicate table rejected',$save(array_replace($payload,['mapping'=>[4=>$tids[0],5=>$tids[0]]]))['status']===400);
    check24('normal table cannot be head',$save(array_replace($payload,['mapping'=>[1=>$tids[0]]]))['status']===400);
    check24('head cannot be normal',$save(array_replace($payload,['mapping'=>[4=>$head]]))['status']===400);
    check24('unknown table rejected',$save(array_replace($payload,['mapping'=>[4=>2147483647]]))['status']===400);
    check24('invalid position rejected',$save(array_replace($payload,['mapping'=>[23=>$tids[0]]]))['status']===400);
    $r=$save($payload);check24('mapping persists',($r['json']['ok']??false)&&($r['json']['data']['mapping'][4]??0)===$tids[0]);
    check24('stale version rejected',$save($payload)['status']===409);
    $found=http24('api/seating_floorplan.php?q='.urlencode($prefix.'guest'),$clients['staff'])['json']['data'];
    check24('search returns guest without phone',count($found)===1&&!array_key_exists('phone',$found[0]));
    $seat=fn($p)=>http24('api/seats.php',$clients['admin'],$p);
    check24('existing assign endpoint works',($seat(['action'=>'bulk_assign','table_id'=>$tids[0],'guest_ids'=>[$gids[0]]])['json']['ok']??false));
    $catalog=http24('api/seating_floorplan.php?catalog=1',$clients['admin'])['json']['data'];
    $members=array_values(array_filter($catalog,fn($g)=>(int)$g['table_id']===$tids[0]));
    check24('catalog identifies assigned guest with remaining seats',count($members)===1&&$members[0]['name']===$prefix.'guest'&&(int)$members[0]['seatable_headcount']===2);
    check24('catalog only returns identification fields',count($members)===1&&array_keys($members[0])===['table_id','name','rsvp_name','relation','seatable_headcount']);
    $db->prepare('UPDATE guests SET head_table_count=1 WHERE id=?')->execute([$gids[0]]);
    $partial=http24('api/seating_floorplan.php?catalog=1',$clients['admin'])['json']['data'];
    $partial=array_values(array_filter($partial,fn($g)=>(int)$g['table_id']===$tids[0]));
    check24('catalog excludes people seated at main table from member count',count($partial)===1&&(int)$partial[0]['seatable_headcount']===1);
    $db->prepare('UPDATE guests SET head_table_count=2 WHERE id=?')->execute([$gids[0]]);
    $allHead=http24('api/seating_floorplan.php?catalog=1',$clients['admin'])['json']['data'];
    check24('catalog omits groups seated entirely at main table',!array_filter($allHead,fn($g)=>(int)$g['table_id']===$tids[0]));
    $db->prepare('UPDATE guests SET head_table_count=0 WHERE id=?')->execute([$gids[0]]);
    $summaryAfter=http24('api/seats.php?summary=1',$clients['admin'])['json']['data'];
    check24('assigning first guest changes one empty table to arranged',(int)$summaryAfter['seated_tables']===(int)$summaryBefore['seated_tables']+1&&(int)$summaryAfter['unseated_tables']===(int)$summaryBefore['unseated_tables']-1);
    check24('arranged people reflect real guest headcount',(int)$summaryAfter['seated']===(int)$summaryBefore['seated']+2);
    check24('duplicate guest assignment rejected',$seat(['action'=>'bulk_assign','table_id'=>$tids[0],'guest_ids'=>[$gids[0]]])['status']===409);
    check24('capacity overflow rejected',$seat(['action'=>'bulk_assign','table_id'=>$tids[1],'guest_ids'=>[$gids[2]]])['status']===409);
    check24('baby dedicated seat rule preserved',($seat(['action'=>'bulk_assign','table_id'=>$tids[1],'guest_ids'=>[$gids[1]]])['json']['ok']??false));
    $page=http24('pages/seats.php',$clients['admin']);check24('actual page includes floorplan',$page['status']===200&&str_contains($page['body'],'seating-floorplan.js'));
}catch(Throwable $e){check24('test ran without exception ('.get_class($e).')',false);}
$cleanup();echo "G24: $pass passed, $fail failed\n";exit($fail?1:0);
