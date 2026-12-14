<?php
// Offline profile compatibility and signing checks; no credentials or database needed.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/includes/env.php';
require dirname(__DIR__) . '/includes/gallery/manifest.php';
require dirname(__DIR__) . '/includes/gallery/r2.php';
function profile_check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS $message\n";
}
$id='71bacde7-8ff5-4ab4-a51e-824d0353e068';$photo='71bacde7-8ff5-4ab4-a51e-824d0353e069';
$row=['version'=>1,'profile'=>GALLERY_PROFILE,'wedding_id'=>1,'album_id'=>$id,'album_title'=>'測試','photo_id'=>$photo,
    'original_name'=>'photo.jpg','sha256'=>str_repeat('a',64),'mime_type'=>'image/jpeg','width'=>6720,'height'=>4480,
    'preview_width'=>6720,'preview_height'=>4480,'thumbnail_width'=>400,'thumbnail_height'=>267,'taken_at'=>null,'sort_order'=>0];
foreach(['original','thumbnail','preview'] as $kind)$row['files'][$kind]=['path'=>'/tmp/photo.jpg',
    'key'=>"family-gallery/$kind/$id/$photo".($kind==='original'?'.jpg':'-'.GALLERY_PROFILE.'.webp'),
    'sha256'=>str_repeat('a',64),'size'=>100,'mime'=>$kind==='original'?'image/jpeg':'image/webp'];
$manifest=tempnam(sys_get_temp_dir(),'gallery-profile-');
$storage=new GalleryR2(['account_id'=>str_repeat('a',32),'bucket'=>'test-gallery','key'=>'fake-test-key','secret'=>'fake-test-secret']);
try {
    foreach(GALLERY_SUPPORTED_PROFILES as $profile){
        $candidate=$row;$candidate['profile']=$profile;
        if($profile!==GALLERY_PROFILE){$candidate['preview_width']=2400;$candidate['preview_height']=1600;}
        foreach(['thumbnail','preview'] as $kind)$candidate['files'][$kind]['key']="family-gallery/$kind/$id/$photo-$profile.webp";
        file_put_contents($manifest,json_encode($candidate));
        profile_check(count(gallery_manifest($manifest))===1,'known manifest profile '.$profile);
        foreach(['original','thumbnail','preview'] as $kind){
            $url=$storage->signedRead($candidate['files'][$kind]['key'],300);
            profile_check(parse_url($url,PHP_URL_SCHEME)==='https','offline signed '.$kind.' '.$profile);
        }
    }
    foreach(['dimensions','unknown','mixed-key'] as $case){
        $bad=$row;
        if($case==='dimensions')$bad['preview_width']=2400;
        if($case==='unknown')$bad['profile']='webp-unknown';
        if($case==='mixed-key')$bad['files']['preview']['key']=str_replace(GALLERY_PROFILE,'webp-v1-400q80-2400q90',$bad['files']['preview']['key']);
        file_put_contents($manifest,json_encode($bad));$rejected=false;
        try{gallery_manifest($manifest);}catch(AppException $e){$rejected=$e->category==='GALLERY_MANIFEST';}
        profile_check($rejected,'reject '.$case);
    }
    foreach(['family-gallery/preview/'.$id.'/'.$photo.'-webp-unknown.webp','../photo.jpg'] as $key){
        $rejected=false;try{$storage->signedRead($key);}catch(AppException $e){$rejected=$e->category==='GALLERY_KEY';}
        profile_check($rejected,'reject untrusted signed path');
    }
} finally { unlink($manifest); }
