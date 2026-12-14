<?php
if(PHP_SAPI!=='cli'||getenv('GA2_ISOLATED_TEST')!=='yes'||getenv('DB_HOST')!=='wedding-demo-db')exit(2);
require dirname(__DIR__).'/includes/db.php';require dirname(__DIR__).'/includes/gallery/import.php';require dirname(__DIR__).'/includes/gallery/r2.php';
$db=getDB();$accounts=json_decode(file_get_contents('/qa/accounts.json'),true,32,JSON_THROW_ON_ERROR);
$db->prepare('UPDATE users SET account=?,password=?,email=?,name=? WHERE id=1')->execute([$accounts['admin']['account'],password_hash($accounts['admin']['password'],PASSWORD_DEFAULT),'ga2-admin@example.test','相簿驗收管理員']);
$admin=$db->query('SELECT * FROM users WHERE id=1')->fetch();
$db->prepare('INSERT INTO users(id,name,account,email,password,group_id,role,status,phone) VALUES(2,?,?,?,?,2,?,\'active\',?)')->execute(['一般測試工作人員',$accounts['staff']['account'],'ga2-staff@example.test',password_hash($accounts['staff']['password'],PASSWORD_DEFAULT),'staff','0900000001']);
$rows=gallery_manifest('/sample/manifest.jsonl');$storage=new GalleryR2(gallery_config());$result=gallery_import($db,$rows,[$storage,'verify'],true);
if($result['added']!==20||$result['albums']!==2)throw new RuntimeException('unexpected sample import');
$db->exec("UPDATE gallery_albums SET status='published' WHERE wedding_id=1");
foreach(['dad'=>'家人（可下載）','viewer'=>'家人（只限瀏覽）','denied'=>'未授權家人'] as $name=>$display){$value=$accounts[$name];$db->prepare('INSERT INTO gallery_members(id,wedding_id,account,display_name,password_hash,status) VALUES(?,1,?,?,?,\'active\')')->execute([$value['id'],$value['account'],$display,password_hash($value['password'],PASSWORD_DEFAULT)]);}
foreach(array_unique(array_column($rows,'album_id')) as $id){$db->prepare('INSERT INTO gallery_album_acl(album_id,member_id,can_download) VALUES(?,?,1)')->execute([$id,$accounts['dad']['id']]);}
foreach($rows as $row)if($row['album_title']==='文定'){$db->prepare('INSERT INTO gallery_album_acl(album_id,member_id,can_download) VALUES(?,?,0)')->execute([$row['album_id'],$accounts['viewer']['id']]);break;}
echo "PASS GA2 synthetic accounts, independent family ACL, 20 real q95 photos / 2 published test albums\n";
