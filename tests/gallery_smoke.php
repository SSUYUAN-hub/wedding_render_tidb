<?php
// Fresh disposable DB only. Never point this test at the existing demo/production DB.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (getenv('APP_ENV') !== 'testing' || getenv('DB_HOST') !== 'wedding-demo-db'
    || getenv('DB_NAME') !== 'wedding_demo' || getenv('GA1_ISOLATED_TEST') !== 'yes') exit(2);
require dirname(__DIR__) . '/includes/env.php';
require dirname(__DIR__) . '/includes/gallery/import.php';
require dirname(__DIR__) . '/includes/gallery/r2.php';
$db = new PDO('mysql:host=wedding-demo-db;dbname=wedding_demo;charset=utf8mb4', 'root', trim(file_get_contents('/run/secrets/test-root')),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
function check(bool $ok, string $name): void { if (!$ok) throw new RuntimeException($name); echo "PASS $name\n"; }
$db->exec('CREATE TABLE weddings (id INT PRIMARY KEY)'); $db->exec('INSERT INTO weddings VALUES (1)');
$sql = file_get_contents(dirname(__DIR__) . '/docker/migrations/20261212_gallery_schema.sql');
$db->exec($sql);
$id = '71bacde7-8ff5-4ab4-a51e-824d0353e068';
$photo = '71bacde7-8ff5-4ab4-a51e-824d0353e069';
$r = ['version'=>1,'profile'=>GALLERY_PROFILE,'wedding_id'=>1,'album_id'=>$id,'album_title'=>'測試相簿','photo_id'=>$photo,
 'original_name'=>'測試.jpg','sha256'=>str_repeat('a',64),'mime_type'=>'image/jpeg','width'=>4000,'height'=>3000,
 'preview_width'=>4000,'preview_height'=>3000,'thumbnail_width'=>400,'thumbnail_height'=>300,'taken_at'=>null,'sort_order'=>0];
foreach (['original','thumbnail','preview'] as $kind) $r['files'][$kind] = ['path'=>'/tmp/test.jpg',
 'key'=>"family-gallery/$kind/$id/$photo".($kind==='original'?'.jpg':'-'.GALLERY_PROFILE.'.webp'),
 'sha256'=>str_repeat($kind==='original'?'a':'b',64),'size'=>100,'mime'=>$kind==='original'?'image/jpeg':'image/webp'];
$manifest = '/tmp/gallery-test-manifest.jsonl'; file_put_contents($manifest,json_encode($r,JSON_UNESCAPED_UNICODE)."\n");
$rows=gallery_manifest($manifest);check(count($rows)===1,'strict manifest accepts valid shape');
$calls=0; $verify=function(array $item)use(&$calls){$calls++;};
$result=gallery_import($db,$rows,$verify,false);
check($result['added']===1 && (int)$db->query('SELECT COUNT(*) FROM gallery_photos')->fetchColumn()===0,'dry run rolls back albums and photos');
$result=gallery_import($db,$rows,$verify,true);check($result['added']===1 && $calls===6,'all three objects verified before commit');
$result=gallery_import($db,$rows,$verify,true);check($result['added']===0 && $result['existing']===1,'same manifest is idempotent');
$db->exec("UPDATE gallery_photos SET status='hidden'");gallery_import($db,$rows,$verify,true);
check($db->query('SELECT status FROM gallery_photos')->fetchColumn()==='hidden','rerun does not resurrect hidden photo');
check($db->query('SELECT status FROM gallery_albums')->fetchColumn()==='draft','import does not publish album');
$bad=$rows;$bad[0]['width']=3999;try{gallery_import($db,$bad,$verify,true);check(false,'conflict accepted');}catch(AppException $e){check($e->category==='GALLERY_CONFLICT','different immutable values reject overwrite');}
try{gallery_import($db,$rows,function(){throw new RuntimeException('fake missing remote');},true);check(false,'missing object accepted');}catch(RuntimeException $e){check(!$db->inTransaction(),'missing remote never starts write transaction');}
$bad=$r;$bad['files']['original']['key']='../wrong';file_put_contents($manifest,json_encode($bad));
try{gallery_manifest($manifest);check(false,'bad key accepted');}catch(AppException $e){check($e->category==='GALLERY_MANIFEST','manifest rejects attacker supplied object key');}
putenv('GALLERY_ENABLED=false');try{gallery_config();check(false,'disabled accepted');}catch(ConfigException $e){check($e->category==='GALLERY_DISABLED','disabled module needs no R2 credentials');}
$fake=['account_id'=>str_repeat('a',32),'bucket'=>'test-gallery','key'=>'fake-test-key','secret'=>'fake-test-secret'];
$storage=new GalleryR2($fake);$url=$storage->signedRead($r['files']['original']['key'],300,"測試\r\n\".jpg");
parse_str(parse_url($url,PHP_URL_QUERY),$query);check(($query['X-Amz-Expires']??null)==='300','SDK signs five minute URL offline');
check(!str_contains($query['response-content-disposition']??'',"\r"),'download filename strips header injection');
unlink($manifest);
echo "Gallery PHP integration complete\n";
