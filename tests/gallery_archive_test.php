<?php
// GA36: offline checks for the streaming ZIP writer and entry names (no DB, no R2). Run: php tests/gallery_archive_test.php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/includes/gallery/archive.php';
$failed=0;function check(bool $ok,string $label){global $failed;echo($ok?'PASS ':'FAIL ').$label."\n";if(!$ok)$failed++;}
$names=gallery_archive_names(['IMG_0001.JPG','img_0001.jpg','../evil/路徑:名稱?.jpg','',"bad\x01name.png",'IMG_0001.JPG']);
check($names===['IMG_0001.JPG','img_0001 (2).jpg','_evil_路徑_名稱_.jpg','photo.jpg','bad_name.png','IMG_0001 (3).JPG'],'entry names are safe and unique');
check(gallery_archive_filename('文定 / 迎娶',12)==='文定 _ 迎娶-12張.zip','download file name');
$files=['IMG_0001.JPG'=>random_bytes(3*1024*1024+17),'空檔.txt'=>'','中文名稱.jpg'=>str_repeat('婚禮',50000)];
$path=tempnam(sys_get_temp_dir(),'gzip');$out=fopen($path,'wb');$sinkCalls=0;
$zip=new GalleryZipWriter(function(string $b)use($out,&$sinkCalls){$sinkCalls++;fwrite($out,$b);});
foreach($files as $name=>$data){$pos=0;$zip->addFile($name,function()use($data,&$pos){$c=substr($data,$pos,65536);$pos+=strlen($c);return $c;},strlen($data));}
$size=$zip->finish();fclose($out);
check($size===filesize($path),'reported size matches bytes written');
$z=new ZipArchive();check($z->open($path,ZipArchive::CHECKCONS)===true,'ZipArchive opens with consistency check');
check($z->numFiles===3,'three entries');
foreach($files as $name=>$data){$st=$z->statName($name);check($st!==false&&$st['size']===strlen($data)&&$st['crc']===crc32($data)&&$st['comp_method']===0,"entry $name size/crc/stored");check($z->getFromName($name)===$data,"entry $name content");}
$z->close();
try{$bad=new GalleryZipWriter(fn($b)=>null);$bad->addFile('x.jpg',fn()=>'',5);check(false,'size mismatch rejected');}catch(AppException $e){check($e->category==='GALLERY_ARCHIVE_SOURCE','size mismatch rejected');}
unlink($path);
check(gallery_archive_key('8f1d2c3b-1a2b-4c3d-8e9f-0a1b2c3d4e5f')==='family-gallery/archives/8f1d2c3b-1a2b-4c3d-8e9f-0a1b2c3d4e5f.zip','archive key format');
echo $failed?"FAILED $failed\n":"ALL PASS\n";exit($failed?1:0);
