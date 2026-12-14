<?php
// GA37: generate the 2048px grid derivative for photos that do not have one yet.
// Default is a dry run; --apply uploads and fills the four medium columns. Prints counts only (no keys or names).
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/includes/gallery/worker.php';
$apply=in_array('--apply',$argv,true);$limit=500;foreach($argv as $a)if(preg_match('/^--limit=(\d{1,5})$/',$a,$m))$limit=max(1,(int)$m[1]);
$db=getDB();
$query=$db->prepare("SELECT id,album_id,original_key,sha256,file_size FROM gallery_photos WHERE medium_key IS NULL AND status='ready' ORDER BY album_id,sort_order,id LIMIT ".$limit);$query->execute();$rows=$query->fetchAll();
echo ($apply?'APPLY':'DRY-RUN').' 待補中尺寸：'.count($rows)." 張\n";
if(!$apply||!$rows)exit(0);
$writer=new GalleryR2(gallery_writer_config());$python=env_optional('GALLERY_PYTHON')??'/opt/gallery-venv/bin/python';$processor=env_optional('GALLERY_PROCESSOR')??'/opt/wedding-tools/docker/gallery/process_photo.py';
$done=0;$failed=0;
foreach($rows as $row){
    $temp=sys_get_temp_dir().'/gallery-medium-'.gallery_id($row['id']).'-'.bin2hex(random_bytes(4));mkdir($temp,0700);
    try{
        $source=$temp.'/source';$writer->fetchFile($row['original_key'],$source);
        if(filesize($source)!==(int)$row['file_size']||!hash_equals($row['sha256'],hash_file('sha256',$source)))throw new AppException('GALLERY_SOURCE','原圖完整性檢查失敗');
        file_put_contents($temp.'/request.json',json_encode(['source'=>$source,'output'=>$temp.'/build','album_id'=>$row['album_id'],'photo_id'=>$row['id']]),LOCK_EX);
        $process=proc_open([$python,$processor,'--medium',$temp.'/request.json'],[0=>['file','/dev/null','r'],1=>['file',$temp.'/out','w'],2=>['file',$temp.'/err','w']],$pipes);
        if(!is_resource($process)||proc_close($process)!==0)throw new AppException('GALLERY_PROCESSOR','中尺寸產生失敗');
        $result=json_decode((string)file_get_contents($temp.'/build/medium.json'),true,8,JSON_THROW_ON_ERROR);
        if($result['key']!==gallery_medium_key($row['album_id'],$row['id'])||!hash_equals($result['sha256'],hash_file('sha256',$result['path']))||max($result['width'],$result['height'])>GALLERY_MEDIUM_EDGE)throw new AppException('GALLERY_FILE','中尺寸產物檢查失敗');
        $writer->putFile($result['key'],$result['path'],'image/webp',$result['sha256']);
        $db->prepare('UPDATE gallery_photos SET medium_key=?,medium_sha256=?,medium_width=?,medium_height=? WHERE id=? AND medium_key IS NULL')->execute([$result['key'],$result['sha256'],$result['width'],$result['height'],$row['id']]);
        $done++;
    }catch(Throwable $e){$failed++;wedding_log('GALLERY_MEDIUM_BACKFILL',$e);}
    finally{$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $f){$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());}rmdir($temp);}
}
echo "完成 $done 張，失敗 $failed 張\n";exit($failed?1:0);
