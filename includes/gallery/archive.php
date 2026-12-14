<?php
// GA36: family ZIP downloads. Built by the background worker into private R2; never packed inside a web request.
require_once __DIR__.'/web.php';

const GALLERY_ARCHIVE_MAX_BYTES = 4000000000;   // user decision: no photo-count limit, 4GB per ZIP (no ZIP64 needed)
const GALLERY_ARCHIVE_TTL = 3600;               // user decision: ZIP object kept 1 hour after it is ready
const GALLERY_ARCHIVE_DOWNLOAD_WINDOW = 3300;   // stop issuing URLs 5 minutes before deletion (signed URLs live 300s)
const GALLERY_ARCHIVE_ACTIVE_PER_MEMBER = 2;

function gallery_archive_key(string $jobId): string { return 'family-gallery/archives/'.gallery_id($jobId).'.zip'; }

// Entry names: original names, made safe for every OS, de-duplicated case-insensitively.
function gallery_archive_names(array $originalNames): array {
    $used=[];$out=[];
    foreach($originalNames as $raw){
        $name=preg_replace('/[\x00-\x1f\x7f\/\\\\:*?"<>|]/u','_',(string)$raw);
        $name=trim((string)$name," .\t");if($name===''||!mb_check_encoding($name,'UTF-8'))$name='photo.jpg';
        if(strlen($name)>200){$ext=pathinfo($name,PATHINFO_EXTENSION);$base=mb_strcut(pathinfo($name,PATHINFO_FILENAME),0,180,'UTF-8');$name=$base.($ext!==''?'.'.$ext:'');}
        $ext=pathinfo($name,PATHINFO_EXTENSION);$base=$ext!==''?substr($name,0,-strlen($ext)-1):$name;$candidate=$name;$n=2;
        while(isset($used[mb_strtolower($candidate,'UTF-8')])){$candidate=$base.' ('.$n++.')'.($ext!==''?'.'.$ext:'');}
        $used[mb_strtolower($candidate,'UTF-8')]=true;$out[]=$candidate;
    }
    return $out;
}

function gallery_archive_filename(string $albumTitle,int $count): string {
    $title=trim((string)preg_replace('/[\x00-\x1f\x7f\/\\\\:*?"<>|]/u','_',$albumTitle)," .");
    if($title==='')$title='家庭相簿';
    return mb_strcut($title,0,150,'UTF-8').'-'.$count.'張.zip';
}

// Minimal streaming ZIP (STORE, UTF-8 names, data descriptors). Total size must stay below 4GiB.
final class GalleryZipWriter {
    private int $offset=0; private array $entries=[]; private int $time; private int $date;
    public function __construct(private $sink) {
        $t=getdate();$this->time=($t['hours']<<11)|($t['minutes']<<5)|intdiv($t['seconds'],2);
        $this->date=(max(1980,$t['year'])-1980<<9)|($t['mon']<<5)|$t['mday'];
    }
    private function emit(string $bytes): void {
        $this->offset+=strlen($bytes);
        if($this->offset>=0xFFFFFFFF)throw new AppException('GALLERY_ARCHIVE_TOO_LARGE','ZIP 超過 4GB 上限');
        ($this->sink)($bytes);
    }
    /** @param callable():string $read returns '' at end of data */
    public function addFile(string $name,callable $read,int $expectedSize): void {
        if(count($this->entries)>=65535)throw new AppException('GALLERY_ARCHIVE_TOO_MANY','ZIP 檔案數超過上限');
        $start=$this->offset;
        $this->emit(pack('VvvvvvVVVvv',0x04034b50,20,0x0808,0,$this->time,$this->date,0,0,0,strlen($name),0).$name);
        $crc=hash_init('crc32b');$size=0;
        while(($chunk=$read())!==''){hash_update($crc,$chunk);$size+=strlen($chunk);$this->emit($chunk);}
        if($size!==$expectedSize)throw new AppException('GALLERY_ARCHIVE_SOURCE','原圖大小與紀錄不符');
        $crc=(int)hexdec(hash_final($crc));
        $this->emit(pack('VVVV',0x08074b50,$crc,$size,$size));
        $this->entries[]=[$name,$crc,$size,$start];
    }
    public function finish(): int {
        $cdStart=$this->offset;
        foreach($this->entries as [$name,$crc,$size,$start]){
            $this->emit(pack('VvvvvvvVVVvvvvvVV',0x02014b50,0x0314,20,0x0808,0,$this->time,$this->date,$crc,$size,$size,strlen($name),0,0,0,0,0x81A40000,$start).$name);
        }
        $count=count($this->entries);
        $this->emit(pack('VvvvvVVv',0x06054b50,0,0,$count,$count,$this->offset-$cdStart,$cdStart,0));
        return $this->offset;
    }
}

function gallery_archive_payload(array $job): array { return json_decode($job['payload'],true,32,JSON_THROW_ON_ERROR); }

// Member-scoped lookup: another member's job id behaves like a missing job.
function gallery_archive_job(mixed $id,array $member,bool $lock=false): array {
    $query=getDB()->prepare("SELECT *,(updated_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL ".GALLERY_ARCHIVE_DOWNLOAD_WINDOW." SECOND)) AS fresh FROM gallery_jobs WHERE id=? AND kind='archive' AND wedding_id=?".($lock?' FOR UPDATE':''));
    $query->execute([gallery_id($id),$member['wedding_id']]);$job=$query->fetch();
    if(!$job||!hash_equals($member['id'],(string)(gallery_archive_payload($job)['member_id']??'')))throw new AppException('GALLERY_DENIED','找不到這份 ZIP');
    return $job;
}

function gallery_archive_status(array $job): array {
    $p=gallery_archive_payload($job);$status=$job['status'];
    if($status==='done'&&!(int)$job['fresh'])$status='expired';
    $messages=['GALLERY_ARCHIVE_CHANGED'=>'相簿內容已變更，請重新選取後再打包。','GALLERY_DENIED'=>'下載權限已變更。','GALLERY_ARCHIVE_TOO_LARGE'=>'超過單一 ZIP 4GB 上限，請分批選取。','RETRY_LIMIT'=>'打包多次中斷，請稍後重試。'];
    return ['id'=>$job['id'],'status'=>$status,'count'=>count($p['photo_ids']??[]),'bytes'=>(int)($p['bytes']??0),'done'=>(int)($p['progress']??0),
        'error'=>$status==='failed'?($messages[$job['last_error']]??'ZIP 暫時無法完成，請重試。'):null];
}
