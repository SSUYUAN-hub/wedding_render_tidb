<?php
// G22H：在 mysql:8.4（與 TiDB 相同的 MySQL 8 語法與保留字）隔離資料庫實際執行喜餅查詢與寫入路徑。
// 只連本測試自己啟動的暫時 mysql:8.4 容器（主機名 g22h-mysql、空密碼、資料庫 t），不連示範庫或正式 TiDB；tests/ 不進網站映像。
// 執行方式見 _封存/G22_正式更新_20261120 的說明；由使用者在本機執行。
if (PHP_SAPI !== 'cli') exit(2);
$SRC = $argv[1] ?? '/src';
$_SESSION=['user_id'=>1,'user_name'=>'測試管理者','group_id'=>1];
$PERM=['admin'=>true,'cakes'=>true,'edit'=>true,'checkin'=>true];
function isAdmin():bool{global $PERM;return $PERM['admin'];}
function hasPermission(string $m):bool{global $PERM;if($m==='cakes'&&$PERM['admin'])return true;return !empty($PERM[$m]);}
function hasEditPermission():bool{global $PERM;return $PERM['admin']||!empty($PERM['edit']);}
function wedding_lock_current_user(PDO $db):?array{return ['id'=>1,'name'=>'測試管理者'];}
require "$SRC/includes/cakes.php";
$db=new PDO('mysql:host=g22h-mysql;dbname=t;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
echo 'MySQL 版本：'.$db->query('SELECT VERSION()')->fetchColumn()."\n";
$db->exec("CREATE TABLE weddings(id INT PRIMARY KEY)");$db->exec("INSERT INTO weddings VALUES(1)");
$db->exec("CREATE TABLE whos(id INT PRIMARY KEY,types VARCHAR(50),main_id INT NOT NULL DEFAULT 0,sort_order INT NOT NULL DEFAULT 0)");
$db->exec("CREATE TABLE guests(id INT AUTO_INCREMENT PRIMARY KEY,wedding_id INT NOT NULL,name VARCHAR(50) NOT NULL,relation VARCHAR(30) DEFAULT NULL,relation_type_id INT DEFAULT NULL,checked_in TINYINT(1) NOT NULL DEFAULT 0,checked_in_at DATETIME DEFAULT NULL,table_id INT DEFAULT NULL,headcount INT NOT NULL DEFAULT 1,head_table_count INT NOT NULL DEFAULT 0)");
$db->exec("CREATE TABLE tables_setup(id INT AUTO_INCREMENT PRIMARY KEY,wedding_id INT NOT NULL,name VARCHAR(50))");
foreach(['20261119_cakes_schema.sql','20261120_cake_rules_schema.sql','20261120_cake_extras_schema.sql'] as $m){foreach(array_filter(array_map('trim',explode(";\n",preg_replace('/^--.*$/m','',file_get_contents("$SRC/docker/migrations/$m"))))) as $stmt)$db->exec($stmt);}
echo "正式遷移檔（G21＋G22＋G23）在 MySQL 8 執行成功\n";
foreach([[1,'男方',0],[2,'女方',0],[3,'共同友人',0],[4,'新郎',1],[5,'爸爸的親友',1],[6,'主婚人-男方',1],[7,'新娘',2],[8,'媽媽的親友',2]] as $i=>[$id,$t,$m])$db->prepare('INSERT INTO whos VALUES(?,?,?,?)')->execute([$id,$t,$m,$i]);
$P=0;$F=0;function ok($c,$n){global $P,$F;if($c){$P++;}else{$F++;echo "FAIL $n\n";}}
function expectErr(callable $f,int $status,string $n){try{$f();ok(false,$n.'（未擋下）');}catch(CakeError $e){ok($e->status===$status,$n.' status='.$e->status.' '.$e->getMessage());}}
function expect409(callable $f,string $n){expectErr($f,409,$n);}
function newGuest($db,$name,$rel,$boxes=null,$src='guests'){$db->beginTransaction();$db->prepare('INSERT INTO guests(wedding_id,name,relation,relation_type_id) VALUES(1,?,?,?)')->execute([$name,mb_substr($name.'關係',0,30),$rel]);$id=(int)$db->lastInsertId();cake_default_for_new_guest($db,1,$id,['id'=>1,'name'=>'測試管理者'],$boxes,$src);$db->commit();return $id;}
function alloc($db,$id){$q=$db->prepare('SELECT * FROM cake_allocations WHERE guest_id=?');$q->execute([$id]);$r=$q->fetch();foreach(['planned_boxes','received_boxes','version'] as $k)$r[$k]=$r[$k]===null?null:(int)$r[$k];return $r;}
function lastLog($db,$id){$q=$db->prepare('SELECT * FROM cake_logs WHERE guest_id <=> ? ORDER BY id DESC LIMIT 1');$q->execute([$id]);return $q->fetch();}

// 1 no rules → system default 1
$a=newGuest($db,'甲',5);ok(alloc($db,$a)['planned_boxes']===1,'無規則預設 1');ok(lastLog($db,$a)['source']==='default'&&lastLog($db,$a)['reason']==='','系統預設來源');
// 2 rules save: 男方=0, 主婚人-男方=1, 未分類=2
$v=cake_rules_view($db,1);ok((array)$v['snapshot']===[],'初始無規則');
$r=cake_write($db,1,['rules'=>['1'=>'0','6'=>'1','0'=>'2','2'=>''],'before'=>[]],'rules');ok($r['changed']===3,'規則儲存 3 項');
ok(count(cake_history($db,1,null,'rule'))===3&&count(cake_history($db,1,null,'stock'))===0,'規則紀錄與總數紀錄分開');
// conflict: stale before
expectErr(fn()=>cake_write($db,1,['rules'=>['1'=>'1'],'before'=>[]],'rules'),409,'規則過期快照被擋');
expectErr(fn()=>cake_write($db,1,['rules'=>['99'=>'1'],'before'=>['0'=>2,'1'=>0,'6'=>1]],'rules'),409,'不存在的關係被擋');
expectErr(fn()=>cake_write($db,1,['rules'=>['1'=>'-1'],'before'=>['0'=>2,'1'=>0,'6'=>1]],'rules'),400,'負數規則被擋');
// 3 priority
$b=newGuest($db,'乙',5);ok(alloc($db,$b)['planned_boxes']===0,'男方子分類沿用男方 0');ok(str_contains(lastLog($db,$b)['reason'],'男方'),'紀錄依關係說明');
$c=newGuest($db,'丙',6);ok(alloc($db,$c)['planned_boxes']===1,'主婚人-男方本層 1');
$d=newGuest($db,'丁',null);ok(alloc($db,$d)['planned_boxes']===2,'未分類規則 2');
$e=newGuest($db,'戊',8);ok(alloc($db,$e)['planned_boxes']===1,'女方無規則→系統 1');
$f=newGuest($db,'己',1);ok(alloc($db,$f)['planned_boxes']===0,'關係直接是第一層男方→0');
$g=newGuest($db,'庚',5,3);ok(alloc($db,$g)['planned_boxes']===3&&lastLog($db,$g)['source']==='guests','新增明確 3 盒（來源新增賓客）');
$h=newGuest($db,'辛',5,0,'import');ok(alloc($db,$h)['planned_boxes']===0&&lastLog($db,$h)['source']==='import'&&lastLog($db,$h)['reason']==='匯入時設定','匯入明確 0 盒');
// deleted relation rule ignored
$db->exec('DELETE FROM whos WHERE id=6');$i=newGuest($db,'壬',6);ok(alloc($db,$i)['planned_boxes']===2,'刪除的關係→未分類規則');
ok(!array_key_exists('6',(array)cake_rules_view($db,1)['snapshot']),'快照排除已刪除關係');
$db->prepare('INSERT INTO whos VALUES(6,?,1,9)')->execute(['主婚人-男方']);
$eff=cake_rule_effective($db,1);ok($eff['5']['boxes']===0&&$eff['0']['boxes']===2&&$eff['7']['boxes']===1,'有效規則表');
// 4 batch overwrite with receipt gate
$db->exec("UPDATE cake_allocations SET received_boxes=1,version=version+1 WHERE guest_id=$c");
$items=fn(array $ids,array $conf=[])=>array_map(fn($id)=>['id'=>$id,'version'=>alloc($db,$id)['version'],'confirmed'=>in_array($id,$conf,true)],$ids);
expectErr(fn()=>cake_write($db,1,['mode'=>'overwrite','items'=>$items([$a,$c]),'planned_boxes'=>'0'],'batch'),409,'有實領未確認被擋');
ok(alloc($db,$a)['planned_boxes']===1,'被擋時整批回滾');
$r=cake_write($db,1,['mode'=>'overwrite','items'=>$items([$a,$c,$b],[$c]),'planned_boxes'=>'0','reason'=>'男方不發'],'batch');
ok($r['changed']===2&&alloc($db,$a)['planned_boxes']===0&&alloc($db,$c)['planned_boxes']===0&&alloc($db,$c)['received_boxes']===1,'覆寫 2 組、實領不變');
ok(lastLog($db,$a)['source']==='batch'&&lastLog($db,$a)['reason']==='男方不發','批次說明寫入');
$cnt=(int)$db->query('SELECT COUNT(*) FROM cake_logs')->fetchColumn();cake_write($db,1,['mode'=>'overwrite','items'=>$items([$a,$b]),'planned_boxes'=>'0'],'batch');ok((int)$db->query('SELECT COUNT(*) FROM cake_logs')->fetchColumn()===$cnt,'同值不產生紀錄');
expectErr(fn()=>cake_write($db,1,['mode'=>'overwrite','items'=>[['id'=>$a,'version'=>0]],'planned_boxes'=>'2'],'batch'),409,'版本過期被擋');
// fill mode keeps set ones; legacy no-mode = fill
$db->exec("UPDATE cake_allocations SET planned_boxes=NULL,version=version+1 WHERE guest_id=$e");
cake_write($db,1,['items'=>$items([$a,$e]),'planned_boxes'=>'5'],'batch');ok(alloc($db,$a)['planned_boxes']===0&&alloc($db,$e)['planned_boxes']===5,'只補未設定（舊用戶端預設）');
expectErr(fn()=>cake_write($db,1,['mode'=>'bad','items'=>$items([$a]),'planned_boxes'=>'1'],'batch'),400,'模式錯誤被擋');
// 5 receive_fix
expectErr(fn()=>cake_write($db,1,['id'=>$a,'version'=>alloc($db,$a)['version'],'received_boxes'=>'1'],'receive_fix'),409,'沒有實領不可由喜餅頁新登記');
$r=cake_write($db,1,['id'=>$c,'version'=>alloc($db,$c)['version'],'received_boxes'=>'0','reason'=>'誤登'],'receive_fix');
ok(alloc($db,$c)['received_boxes']===0&&lastLog($db,$c)['source']==='cakes_fix'&&lastLog($db,$c)['reason']==='誤登'&&$r['stats']['received_boxes']===0,'實領更正與統計');
expectErr(fn()=>cake_write($db,1,['id'=>$c,'version'=>0,'received_boxes'=>'2'],'receive_fix'),409,'實領更正過期被擋');
// 6 permissions
$PERM=['admin'=>false,'cakes'=>true,'edit'=>false,'checkin'=>true];
expectErr(fn()=>cake_write($db,1,['mode'=>'overwrite','items'=>$items([$a]),'planned_boxes'=>'1'],'batch'),403,'無編輯權限不可批次');
expectErr(fn()=>cake_write($db,1,['id'=>$c,'version'=>alloc($db,$c)['version'],'received_boxes'=>'1'],'receive_fix'),403,'無編輯權限不可更正');
expectErr(fn()=>cake_write($db,1,['rules'=>[],'before'=>[]],'rules'),403,'無編輯權限不可改規則');
ok(cake_can_edit()===false,'cake_can_edit false');
$PERM=['admin'=>false,'cakes'=>false,'edit'=>true,'checkin'=>true];ok(cake_can_edit()===false,'無喜餅權限');
$PERM=['admin'=>true,'cakes'=>true,'edit'=>true,'checkin'=>true];
// 7 stats unchanged formula
$s=cake_stats($db,1);ok($s['groups_unset']===0,'統計可算');
// 8 rule clear
$r=cake_write($db,1,['rules'=>['1'=>''],'before'=>['0'=>2,'1'=>0,'6'=>1]],'rules');ok($r['changed']===1&&!isset(cake_rule_map($db,1)[1]),'清除規則');
// G22R2 extra
$db->exec("UPDATE guests SET checked_in=0 WHERE id=$e");
$r=cake_write($db,1,['id'=>$e,'version'=>alloc($db,$e)['version'],'received_boxes'=>'2'],'receive_checkin');
ok(alloc($db,$e)['received_boxes']===2,'G22R2 報到登記');
cake_write($db,1,['id'=>$e],'undo_checkin');ok(alloc($db,$e)['received_boxes']===null&&lastLog($db,$e)['source']==='undo'&&(int)$db->query("SELECT checked_in FROM guests WHERE id=$e")->fetchColumn()===0,'G22R2 取消報到清除');
expectErr(fn()=>cake_write($db,1,['id'=>$e],'undo_checkin'),409,'G22R2 未報到不可取消');

    // G23 手動加入（非賓客）喜餅對象
    $XS0 = cake_stats($db, 1);
    $r = cake_write($db, 1, ['name' => '主持人甲', 'role' => '主持人', 'planned_boxes' => '2', 'note' => ''], 'extra_add');
    $xq = $db->prepare('SELECT id,version FROM cake_extras WHERE wedding_id=? AND name=?'); $xq->execute([1, '主持人甲']); $xr = $xq->fetch(); $xid = (int)$xr['id'];
    $XS1 = cake_stats($db, 1);
    ok($xid > 0 && $XS1['planned_boxes'] === $XS0['planned_boxes'] + 2 && $XS1['groups_set'] === $XS0['groups_set'] + 1 && $XS1['issue_boxes'] === $XS0['issue_boxes'] + 2 && $XS1['extra_groups'] === $XS0['extra_groups'] + 1, 'G23 手動加入計入已設定與應發放');
    $xrow = null; foreach (cake_rows($db, 1) as $row) if ($row['id'] === -$xid) $xrow = $row;
    ok($xrow !== null && $xrow['extra'] === true && $xrow['_side'] === 'extra' && $xrow['relation'] === '主持人', 'G23 名單以負數 id 與「手動加入」分組呈現');
    expect409(fn() => cake_write($db, 1, ['id' => $xid, 'version' => 0, 'received_boxes' => '3'], 'extra_receive'), 'G23 登記領取版本過期被擋（409）');
    cake_write($db, 1, ['id' => $xid, 'version' => (int)$xr['version'], 'received_boxes' => '3', 'reason' => '多拿一盒'], 'extra_receive');
    $XS2 = cake_stats($db, 1);
    ok($XS2['received_boxes'] === $XS0['received_boxes'] + 3 && $XS2['issue_boxes'] === $XS0['issue_boxes'] + 3 && $XS2['received_groups'] === $XS0['received_groups'] + 1, 'G23 登記領取（多領）計入實領與應發放');
    $xq->execute([1, '主持人甲']); $xr = $xq->fetch();
    cake_write($db, 1, ['id' => $xid, 'version' => (int)$xr['version'], 'name' => '主持人甲', 'role' => '婚禮主持人', 'planned_boxes' => '3', 'note' => '代表公司'], 'extra_edit');
    ok(count(cake_history($db, 1, -$xid)) >= 4, 'G23 每筆異動寫入該對象的紀錄');
    $xq->execute([1, '主持人甲']); $xr = $xq->fetch();
    cake_write($db, 1, ['id' => $xid, 'version' => (int)$xr['version']], 'extra_delete');
    $XS3 = cake_stats($db, 1); $sameAsBefore = true; foreach (['planned_boxes', 'groups_set', 'received_boxes', 'issue_boxes', 'unreceived_boxes', 'remaining_total', 'extra_groups'] as $k) if ($XS3[$k] !== $XS0[$k]) $sameAsBefore = false;
    $del = array_values(array_filter(cake_history($db, 1, null, ['stock', 'extra_delete']), fn($l) => $l['action'] === 'extra_delete'));
    ok($sameAsBefore && $del && str_contains($del[0]['reason'], '主持人甲'), 'G23 刪除後統計加回、刪除紀錄可在總數修改紀錄查到');

// 喜餅頁、PDF、報到頁會呼叫的讀取函式全部跑一次（只要 MySQL 8 能解析就通過）
$rows=cake_rows($db,1);$st=cake_stats($db,1);$rv=cake_rules_view($db,1);cake_history($db,1,null,'stock');cake_history($db,1,null,'rule');
ok(is_array($rows)&&isset($st['received_groups'],$st['issue_boxes'],$st['remaining_total'])&&isset($rv['tree']),'MySQL 8 讀取查詢（名單／統計／規則／紀錄）');
ok($st['issue_boxes']===$st['received_boxes']+$st['unreceived_boxes'],'應發放總數＝實領＋尚未領取');
echo "MySQL 8 喜餅測試：通過 {$P}／失敗 {$F}\n";
exit($F?1:0);
