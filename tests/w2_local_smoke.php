<?php
// 本機 W2 整合驗收：僅供隔離副本；不部署、不輸出帳密或原始回應。
if (PHP_SAPI !== 'cli') exit(2);
require '/var/www/html/wedding/includes/rate_limit.php';
if (APP_ENV !== 'testing' || env_raw('DB_HOST') !== 'wedding-demo-db' || env_raw('DB_NAME') !== 'wedding_demo'
    || env_bool('PUSH_ENABLED', true) || !is_file('/tmp/w2-local-approved-testing.flag')
    || (posix_getpwuid(posix_geteuid())['name'] ?? '') !== 'www-data') { fwrite(STDERR,"Wrong test environment\n"); exit(2); }

function request(array $job): array {
    $headers=['Origin: http://127.0.0.1:8080'];
    if (!empty($job['cookie'])) $headers[]='Cookie: PHPSESSID='.$job['cookie'];
    $content='';
    if (isset($job['json'])) { $content=json_encode($job['json']); $headers[]='Content-Type: application/json'; }
    if (isset($job['form'])) { $content=http_build_query($job['form']); $headers[]='Content-Type: application/x-www-form-urlencoded'; }
    if (isset($job['csrf'])) $headers[]='X-CSRF-Token: '.$job['csrf'];
    $ctx=stream_context_create(['http'=>['method'=>$job['method']??'GET','header'=>implode("\r\n",$headers),'content'=>$content,
        'ignore_errors'=>true,'follow_location'=>0,'timeout'=>20]]);
    $body=(string)@file_get_contents('http://127.0.0.1:8080'.$job['path'],false,$ctx);
    $status=0; $sid=$job['cookie']??null; $cache='';
    foreach ($http_response_header??[] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#',$line,$m)) $status=(int)$m[1];
        if (preg_match('/^Set-Cookie: PHPSESSID=([^;]+)/i',$line,$m)) $sid=$m[1];
        if (stripos($line,'Cache-Control:')===0) $cache=$line;
    }
    return ['status'=>$status,'body'=>$body,'json'=>json_decode($body,true),'cookie'=>$sid,'cache'=>$cache];
}
if (($argv[1]??'')==='--http') {
    echo json_encode(request(json_decode(stream_get_contents(STDIN),true)));exit;
}
function start_job(array $job): array {
    $proc=proc_open([PHP_BINARY,__FILE__,'--http'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($proc)) throw new RuntimeException('child unavailable');
    fwrite($pipes[0],json_encode($job));fclose($pipes[0]);return [$proc,$pipes];
}
function finish_job(array $handle): array {
    [$proc,$pipes]=$handle;$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    if(proc_close($proc)!==0 || $err!=='')throw new RuntimeException('HTTP child failed');
    return json_decode($out,true)??[];
}
$pass=0;$fail=0;
function verify(string $name,bool $ok): void { global $pass,$fail; if($ok)$pass++;else$fail++;echo ($ok?'PASS ':'FAIL ').$name."\n"; }
function login(string $account,string $pw): array {
    $g=request(['path'=>'/wedding/login.php']);
    if(!preg_match('/name="csrf" value="([a-f0-9]+)"/',$g['body'],$m))throw new RuntimeException('login csrf missing');
    $p=request(['method'=>'POST','path'=>'/wedding/login.php','cookie'=>$g['cookie'],'form'=>['account'=>$account,'password'=>$pw,'csrf'=>$m[1]]]);
    if($p['status']!==302)throw new RuntimeException('test login failed');
    $page=request(['path'=>'/wedding/password.php','cookie'=>$p['cookie']]);
    if(!preg_match('/const CSRF = "([a-f0-9]+)";/',$page['body'],$m))throw new RuntimeException('API csrf missing');
    return ['cookie'=>$p['cookie'],'csrf'=>$m[1]];
}
function fingerprint(PDO $db): string {
    $rows=[];foreach($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t){
        if(!preg_match('/^[a-z_]+$/',$t))throw new RuntimeException('table name');
        $rows[$t]=$db->query("SELECT * FROM `$t` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    }return hash('sha256',json_encode($rows));
}
$db=getDB();
$run=bin2hex(random_bytes(4));$prefix='W2'.$run;
$fields=['title','groom','bride','wedding_date','venue','venue_county','venue_district','venue_address','venue_phone','maps_url','driving_note','rsvp_enabled'];
$before=fingerprint($db);$saved=$db->query('SELECT * FROM weddings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
if(!$saved || (int)$saved['rsvp_enabled']!==1)throw new RuntimeException('expected default open');
$uids=[];$gids=[];$cookies=[];$guestNames=[];$jobs=[];
$cleanup=function()use($db,$run,$saved,&$uids,&$cookies,&$guestNames,$before):void{
    if($db->inTransaction())$db->rollBack();
    $db->prepare('UPDATE weddings SET title=?,rsvp_enabled=? WHERE id=1')->execute([$saved['title'],$saved['rsvp_enabled']]);
    foreach($guestNames as $name){
        $st=$db->prepare('SELECT id FROM guests WHERE wedding_id=1 AND name=?');$st->execute([$name]);
        foreach($st->fetchAll(PDO::FETCH_COLUMN) as $id){$db->prepare('DELETE FROM guest_logs WHERE wedding_id=1 AND guest_id=?')->execute([$id]);$db->prepare('DELETE FROM guests WHERE id=? AND name=?')->execute([$id,$name]);}
    }
    foreach($cookies as $sid)request(['path'=>'/wedding/logout.php','cookie'=>$sid]);
    foreach($uids as $id=>$acc)$db->prepare('DELETE FROM users WHERE id=? AND account=?')->execute([$id,$acc]);
    foreach(['rsvp_submit_ip','rsvp_match_ip'] as $scope)rl_reset($scope,'127.0.0.1');
    verify('cleanup restores all original table rows',fingerprint($db)===$before);
};
try{
    $locked=$db->query('SELECT id FROM `groups` WHERE is_locked=1 ORDER BY id LIMIT 1')->fetchColumn();
    $normal=$db->query('SELECT id FROM `groups` WHERE is_locked=0 ORDER BY id LIMIT 1')->fetchColumn();
    if(!$locked || !$normal)throw new RuntimeException('demo groups missing');
    $clients=[];
    foreach(['admin'=>$locked,'staff'=>$normal] as $role=>$group){
        $acc=strtolower($prefix).'_'.$role;$pw='W2-'.bin2hex(random_bytes(12));
        $st=$db->prepare('INSERT INTO users (account,password,name,email,group_id,role,status) VALUES (?,?,?,?,?,?,?)');
        $st->execute([$acc,password_hash($pw,PASSWORD_DEFAULT),$acc,$acc.'@example.invalid',$group,$role==='admin'?'admin':'staff','active']);
        $uids[(int)$db->lastInsertId()]=$acc;$clients[$role]=login($acc,$pw);$cookies[]=$clients[$role]['cookie'];
    }
    foreach(['rsvp_submit_ip','rsvp_match_ip'] as $scope)rl_reset($scope,'127.0.0.1');
    $admin=$clients['admin'];$staff=$clients['staff'];
    $api=fn(array $payload,?array $client=null)=>request(($client??$admin)+['method'=>'POST','path'=>'/wedding/api/wedding.php','json'=>$payload]);
    $load=fn()=>request($admin+['path'=>'/wedding/api/wedding.php']);
    $data=$load()['json']['data'];$payload=['action'=>'save'];foreach($fields as $f)$payload[$f]=(string)($data[$f]??'');
    $set=function(string $value)use($api,$payload){return $api(array_replace($payload,['rsvp_enabled'=>$value]));};
    $page=request($admin+['path'=>'/wedding/pages/wedding.php']);
    verify('administrator can open actual settings page',$page['status']===200 && str_contains($page['body'],'id="w-rsvp"'));
    verify('actual settings API defaults to open',(int)$data['rsvp_enabled']===1);
    verify('anonymous settings API denied',request(['path'=>'/wedding/api/wedding.php'])['status']===401);
    verify('staff settings page denied',request($staff+['path'=>'/wedding/pages/wedding.php'])['status']===403);
    verify('staff cannot close questionnaire',$api(array_replace($payload,['rsvp_enabled'=>'0']),$staff)['status']===403);
    $bad=$admin;unset($bad['csrf']);
    verify('missing CSRF rejected',$api(array_replace($payload,['rsvp_enabled'=>'0']),$bad)['status']===403);
    verify('invalid flag rejected',$api(array_replace($payload,['rsvp_enabled'=>'true']))['status']===400);
    $missing=$payload;unset($missing['rsvp_enabled']);verify('missing flag rejected',$api($missing)['status']===400);
    verify('invalid saves leave switch open',(int)$db->query('SELECT rsvp_enabled FROM weddings WHERE id=1')->fetchColumn()===1);
    $form=request(['path'=>'/wedding/rsvp-form.php']);
    verify('open entry serves original questionnaire',$form['status']===200 && str_contains($form['body'],'id="w-rsvp"')===false && str_contains($form['body'],'rsvp_submit.php'));
    $table=$db->query('SELECT id FROM tables_setup WHERE wedding_id=1 ORDER BY id LIMIT 1')->fetchColumn();
    if(!$table)throw new RuntimeException('demo table missing');
    $name=$prefix.'guest';$guestNames[]=$name;$phone='09'.str_pad((string)random_int(0,99999999),8,'0',STR_PAD_LEFT);$token=bin2hex(random_bytes(10));
    $st=$db->prepare("INSERT INTO guests(wedding_id,name,checkin_token,table_id,rsvp_status,headcount,not_in_list) VALUES(1,?,?,?,'pending',1,0)");$st->execute([$name,$token,$table]);$id=(int)$db->lastInsertId();
    $m=request(['method'=>'POST','path'=>'/wedding/api/rsvp_match.php','form'=>['name'=>$name,'phone'=>$phone]]);
    verify('open matching finds predefined guest',($m['json']['ok']??false) && ($m['json']['data'][0]['id']??0)===$id);
    $submit=['name'=>$name,'phone'=>$phone,'count'=>'1','meal'=>'normal','event_type'=>'dinner','matched_guest_id'=>(string)$id,'matched_ticket'=>$m['json']['ticket']??''];
    verify('administrator closes through real API',($set('0')['json']['ok']??false)===true);
    verify('closed flag persisted in database',(int)$db->query('SELECT rsvp_enabled FROM weddings WHERE id=1')->fetchColumn()===0);
    verify('GET API reports closed',(int)$load()['json']['data']['rsvp_enabled']===0);
    $closed=request(['path'=>'/wedding/rsvp-form.php']);
    verify('closed entry shows cutoff and no original form',$closed['status']===200 && str_contains($closed['body'],'出席回覆已截止') && !str_contains($closed['body'],'rsvp_submit.php'));
    verify('cutoff response forbids caching',stripos($closed['cache'],'no-store')!==false);
    $afterClose=fingerprint($db);
    $match=request(['method'=>'POST','path'=>'/wedding/api/rsvp_match.php','form'=>['name'=>$name,'phone'=>$phone]]);
    verify('closed matching rejects without guest data',$match['status']===403 && ($match['json']['closed']??false) && !isset($match['json']['data']));
    $r=request(['method'=>'POST','path'=>'/wedding/rsvp_submit.php','form'=>$submit]);
    verify('previously opened form cannot submit after close',$r['status']===403 && ($r['json']['reload']??false));
    $stray=$submit;unset($stray['matched_guest_id'],$stray['matched_ticket']);$stray['name']=$prefix.'new';$guestNames[]=$stray['name'];
    verify('direct unmatched submission rejected',request(['method'=>'POST','path'=>'/wedding/rsvp_submit.php','form'=>$stray])['status']===403);
    verify('closed requests change no database rows',fingerprint($db)===$afterClose);
    verify('administrator reopens through API',($set('1')['json']['ok']??false)===true);
    $r=request(['method'=>'POST','path'=>'/wedding/rsvp_submit.php','form'=>$submit]);
    verify('same valid form succeeds after reopen',($r['json']['ok']??false)===true);
    $row=$db->query('SELECT * FROM guests WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);
    verify('original administrative table retained',(int)$row['table_id']===(int)$table && $row['checkin_token']===$token && $row['rsvp_status']==='confirmed');
    verify('close again succeeds',($set('0')['json']['ok']??false)===true);
    $lookup=request(['method'=>'POST','path'=>'/wedding/checkin_lookup_submit.php','form'=>['name'=>$name,'phone'=>substr($phone,-4)]]);
    verify('existing checkin lookup works while closed',($lookup['json']['ok']??false) && ($lookup['json']['data']['checkin_token']??'')===$token);
    $qr=request($admin+['path'=>'/wedding/api/checkin.php?token='.urlencode($token)]);
    verify('staff QR lookup works while closed',($qr['json']['ok']??false) && (int)($qr['json']['data']['id']??0)===$id);
    $checkin=request($admin+['method'=>'POST','path'=>'/wedding/api/checkin.php','json'=>['action'=>'checkin','id'=>$id]]);
    verify('staff checkin works while closed',($checkin['json']['ok']??false)===true);
    $twice=request($admin+['method'=>'POST','path'=>'/wedding/api/checkin.php','json'=>['action'=>'checkin','id'=>$id]]);
    verify('duplicate checkin remains blocked',$twice['status']===409);
    // 確定性競爭：管理者未提交的關閉，讓早期讀看到 1，但最後寫入必須等鎖後看到 0。
    $set('1');
    $race=$prefix.'race';$guestNames[]=$race;
    $raceForm=['name'=>$race,'phone'=>'09'.str_pad((string)random_int(0,99999999),8,'0',STR_PAD_LEFT),'count'=>'1','meal'=>'normal','event_type'=>'dinner'];
    $monitor=new PDO('mysql:host=wedding-demo-db;dbname=wedding_demo;charset=utf8mb4',env_required('DB_USER'),env_required('DB_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->beginTransaction();$db->query('SELECT id FROM weddings WHERE id=1 FOR UPDATE')->fetch();$db->exec('UPDATE weddings SET rsvp_enabled=0 WHERE id=1');
    $job=start_job(['method'=>'POST','path'=>'/wedding/rsvp_submit.php','form'=>$raceForm]);
    $waited=false;
    for($i=0;$i<80;$i++){
        foreach($monitor->query('SHOW PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $process){
            $q=strtolower((string)($process['Info']??''));
            if(str_contains($q,'select id, rsvp_enabled from weddings') && str_contains($q,'for update'))$waited=true;
        }if($waited)break;usleep(50000);
    }
    $db->commit();$result=finish_job($job);
    verify('concurrent submission reached final row lock',$waited);
    verify('closing commit rejects stale-open submission',$result['status']===403 && ($result['json']['closed']??false));
    $c=$db->prepare('SELECT COUNT(*) FROM guests WHERE name=?');$c->execute([$race]);verify('race inserts no guest',(int)$c->fetchColumn()===0);
    verify('reopen restores questionnaire',($set('1')['json']['ok']??false) && str_contains(request(['path'=>'/wedding/rsvp-form.php'])['body'],'rsvp_submit.php'));
    $all=$db->query('SELECT * FROM weddings WHERE id=1')->fetch(PDO::FETCH_ASSOC);verify('other wedding fields untouched',$all===$saved);
    $testTitle='W2 <img src=x onerror=window.__w2Injected=1> & "祝福"';
    $titlePayload=array_replace($payload,['title'=>$testTitle]);
    verify('save wedding title through actual API',($api($titlePayload)['json']['ok']??false)===true);
    $expected=htmlspecialchars($testTitle,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    foreach([
        ['首頁','/wedding/index.php',[], $expected],
        ['出席回覆','/wedding/rsvp-form.php',[],'出席回覆｜'.$expected],
        ['報到查詢','/wedding/checkin_lookup.php',[],'報到查詢｜'.$expected],
        ['婚禮資料','/wedding/pages/wedding.php',$admin,'婚禮資料｜'.$expected],
        ['賓客管理','/wedding/pages/guests.php',$admin,'賓客管理｜'.$expected],
    ] as [$label,$path,$client,$title]){
        $r=request($client+['path'=>$path]);
        preg_match('/<title>(.*?)<\/title>/s',$r['body'],$match);
        verify($label.' browser title uses escaped wedding name',$r['status']===200 && ($match[1]??'')===$title);
        verify($label.' contains no raw injected title',!str_contains($r['body'],$testTitle));
        if($client){
            verify($label.' sidebar has names then wedding title then system',preg_match('/class="sidebar-couple"[^>]*>.*?<\/span>\s*<span class="sidebar-wedding-title">'.preg_quote($expected,'/').'<\/span>\s*<small>婚禮管理系統<\/small>/s',$r['body'])===1);
        }
    }
    verify('close after changed title',($api(array_replace($titlePayload,['rsvp_enabled'=>'0']))['json']['ok']??false)===true);
    $closed=request(['path'=>'/wedding/rsvp-form.php']);
    verify('cutoff title also uses escaped wedding name',str_contains($closed['body'],'<title>出席回覆已截止｜'.$expected.'</title>') && !str_contains($closed['body'],$testTitle));
    verify('restore title and switch through actual API',($api($payload)['json']['ok']??false)===true);
    verify('homepage visible couple heading retained',str_contains(request(['path'=>'/wedding/index.php'])['body'],htmlspecialchars($saved['groom'],ENT_QUOTES,'UTF-8')));

}catch(Throwable $e){verify('integration execution ('.get_class($e).')',false);}
finally{$cleanup();}
echo "W2 integration: {$pass} passed, {$fail} failed\n";
exit($fail?1:0);
