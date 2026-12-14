<?php
// GA37 offline checks: optional medium derivative in manifests and the signing whitelist. No DB, no network.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/includes/env.php';
require dirname(__DIR__).'/includes/gallery/manifest.php';
require dirname(__DIR__).'/includes/gallery/r2.php';
$failed=0;function check(bool $ok,string $label){global $failed;echo($ok?'PASS ':'FAIL ').$label."\n";if(!$ok)$failed++;}
$album='71bacde7-8ff5-4ab4-a51e-824d0353e068';$photo='71bacde7-8ff5-4ab4-a51e-824d0353e069';
$row=['version'=>1,'profile'=>GALLERY_PROFILE,'wedding_id'=>1,'album_id'=>$album,'album_title'=>'測試','photo_id'=>$photo,'original_name'=>'photo.jpg','sha256'=>str_repeat('a',64),
 'mime_type'=>'image/jpeg','width'=>6720,'height'=>4480,'preview_width'=>6720,'preview_height'=>4480,'thumbnail_width'=>400,'thumbnail_height'=>267,'taken_at'=>null,'sort_order'=>0];
foreach(['original','thumbnail','preview'] as $k)$row['files'][$k]=['path'=>'/tmp/x','key'=>"family-gallery/$k/$album/$photo".($k==='original'?'.jpg':'-'.GALLERY_PROFILE.'.webp'),'sha256'=>str_repeat('a',64),'size'=>100,'mime'=>$k==='original'?'image/jpeg':'image/webp'];
$medium=$row;$medium['files']['medium']=['path'=>'/tmp/x','key'=>gallery_medium_key($album,$photo),'sha256'=>str_repeat('b',64),'size'=>100,'mime'=>'image/webp'];$medium['medium_width']=2048;$medium['medium_height']=1365;
function accepts(array $r): bool {$f=tempnam(sys_get_temp_dir(),'gm');file_put_contents($f,json_encode($r,JSON_UNESCAPED_UNICODE)."\n");try{gallery_manifest($f);return true;}catch(AppException){return false;}finally{unlink($f);}}
check(accepts($row),'legacy row without medium accepted');
check(accepts($medium),'row with medium accepted');
$bad=$medium;$bad['files']['medium']['key']="family-gallery/medium/$album/$photo-m1600q80.webp";check(!accepts($bad),'wrong medium spec rejected');
$bad=$medium;$bad['medium_width']=4096;check(!accepts($bad),'medium larger than 2048 rejected');
$bad=$medium;unset($bad['medium_height']);check(!accepts($bad),'medium without size rejected');
$bad=$row;$bad['files']['extra']=$row['files']['thumbnail'];check(!accepts($bad),'unknown object kind rejected');
$r2=new GalleryR2(['account_id'=>str_repeat('a',32),'bucket'=>'test-gallery','key'=>'fake-test-key','secret'=>'fake-test-secret']);
try{$u=$r2->signedRead(gallery_medium_key($album,$photo));check(str_contains(parse_url($u,PHP_URL_PATH),'/family-gallery/medium/'),'medium key can be signed');}catch(Throwable){check(false,'medium key can be signed');}
try{$r2->signedRead("family-gallery/medium/$album/$photo-m4096q99.webp");check(false,'other medium spec cannot be signed');}catch(AppException){check(true,'other medium spec cannot be signed');}
echo $failed?"FAILED $failed\n":"ALL PASS\n";exit($failed?1:0);
