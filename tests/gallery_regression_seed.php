<?php
// Fresh-disposable regression DB only: no existing demo or private account files used.
if(PHP_SAPI!=='cli'||getenv('GA1_ISOLATED_TEST')!=='yes'||getenv('DB_HOST')!=='wedding-demo-db')exit(2);
$password=trim(file_get_contents('/run/secrets/test-root'));
$db=new PDO('mysql:host=wedding-demo-db;charset=utf8mb4','root',$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('DROP DATABASE wedding_demo');$db->exec('CREATE DATABASE wedding_demo CHARACTER SET utf8mb4');$db->exec('USE wedding_demo');
$schema=file_get_contents(dirname(__DIR__).'/docker/tidb/01_schema_tidb.sql');
// Only the disposable MariaDB fixture removes TiDB's table option.
$db->exec(str_replace(' AUTO_ID_CACHE=1','',$schema));
foreach(['20261124_seating_floorplans_schema.sql','20261124_budget_details_schema.sql'] as $file)$db->exec(file_get_contents(dirname(__DIR__).'/docker/migrations/'.$file));
$perms=json_encode(array_fill_keys(['guests','rsvp','seats','checkin','gift','cakes','budget','account','edit'],1));
$g=$db->prepare('INSERT INTO `groups` (id,name,is_locked,permissions) VALUES (?,?,?,?)');
$g->execute([1,'隔離測試管理員',1,$perms]);$g->execute([2,'隔離測試組甲',0,$perms]);$g->execute([3,'隔離測試組乙',0,$perms]);
$db->prepare('INSERT INTO users (id,name,account,email,password,group_id,role,status,phone) VALUES (1,?,?,?,?,1,\'admin\',\'active\',?)')
 ->execute(['隔離測試帳號','ga1_fixture','ga1-fixture@example.test',password_hash(bin2hex(random_bytes(20)),PASSWORD_DEFAULT),'0900000000']);
$db->exec("INSERT INTO weddings(id,owner_id,title,bride,groom,wedding_date) VALUES (1,1,'隔離測試婚禮','測試新娘','測試新郎','2026-12-06')");
$db->exec("INSERT INTO whos(id,types,main_id,sort_order) VALUES (1,'男方',0,0),(2,'女方',0,1)");
$db->exec('INSERT INTO cake_settings(wedding_id) VALUES (1)');
echo "PASS fresh synthetic regression fixture created\n";
