<?php
if(PHP_SAPI!=='cli'||getenv('GA1_ISOLATED_TEST')!=='yes'||getenv('DB_HOST')!=='wedding-demo-db')exit(2);
require dirname(__DIR__).'/includes/env.php';
require dirname(__DIR__).'/includes/gallery/import.php';
$db=new PDO('mysql:host=wedding-demo-db;dbname=wedding_demo;charset=utf8mb4','root',trim(file_get_contents('/run/secrets/test-root')),
 [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$rows=gallery_manifest('/sample/manifest.jsonl');
$verify=function(array $item):void{}; // OFFLINE metadata fixture; never a real R2 verification.
$a=gallery_import($db,$rows,$verify,true);$b=gallery_import($db,$rows,$verify,true);
if($a['added']!==20||$b['added']!==0||$b['existing']!==20||$a['albums']!==2)throw new RuntimeException('fixture import failed');
if((int)$db->query("SELECT COUNT(*) FROM gallery_albums WHERE status<>'draft'")->fetchColumn()!==0)throw new RuntimeException('published');
echo "PASS 20-photo metadata fixture: 2 draft albums, rerun still 20 photos; remote check mocked, no cloud upload\n";
