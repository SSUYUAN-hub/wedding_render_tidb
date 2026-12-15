<?php
require_once __DIR__ . '/config.php';

final class GalleryR2 {
    private Aws\S3\S3Client $client;
    public function __construct(private readonly array $config) {
        $this->client = new Aws\S3\S3Client([
            'version' => 'latest', 'region' => 'auto',
            'endpoint' => 'https://' . $config['account_id'] . '.r2.cloudflarestorage.com',
            'credentials' => ['key' => $config['key'], 'secret' => $config['secret']],
            'signature_version' => 'v4', 'use_path_style_endpoint' => true,
            'http' => ['connect_timeout' => 10, 'timeout' => 60], 'retries' => 3,
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
        ]);
    }
    public function probe(): void {
        // Bucket-scoped token: never list all account buckets or print object names.
        $this->client->listObjectsV2(['Bucket' => $this->config['bucket'],
            'Prefix' => 'family-gallery/', 'MaxKeys' => 1]);
    }
    public function verify(array $item): void {
        $head = $this->client->headObject(['Bucket' => $this->config['bucket'], 'Key' => $item['key']]);
        if ((int)$head['ContentLength'] !== $item['size']
            || ($head['Metadata']['sha256'] ?? '') !== $item['sha256']
            || ($head['ContentType'] ?? '') !== $item['mime']) {
            throw new AppException('GALLERY_OBJECT_MISMATCH', 'R2 物件大小、類型或 SHA256 標記不一致');
        }
    }
    // Only call after application authorization; this class does not grant permissions.
    public function signedRead(string $trustedKey, int $seconds = 300, ?string $name = null): string {
        $uuid = '[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}';
        $pattern = '~^family-gallery/(?:original/' . $uuid . '/' . $uuid . '\.(?:jpg|png|webp)'
            . '|(?:thumbnail|preview)/' . $uuid . '/' . $uuid . '-(?:webp-v1-400q80-2400q90|webp-v2-400q80-fullq95)\.webp'
            . '|medium/' . $uuid . '/' . $uuid . '-m2048q90\.webp'
            . '|archives/' . $uuid . '\.zip)$~D';
        if ($seconds < 30 || $seconds > 1800 || !preg_match($pattern, $trustedKey)) {
            throw new AppException('GALLERY_KEY', '相簿物件路徑或期限錯誤');
        }
        $args = ['Bucket' => $this->config['bucket'], 'Key' => $trustedKey];
        if ($name !== null) {
            $safe = preg_replace('/[\x00-\x1f\x7f"\\\\]/u', '', $name);
            $args['ResponseContentDisposition'] = 'attachment; filename="photo"; filename*=UTF-8\'\'' . rawurlencode($safe);
        }
        return (string)$this->client->createPresignedRequest(
            $this->client->getCommand('GetObject', $args), '+' . $seconds . ' seconds')->getUri();
    }

    private function privateKey(string $key): void {
        $uuid='[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}';
        if(preg_match('~^family-gallery/incoming/'.$uuid.'\.(?:jpg|png|webp)$~D',$key))return;
        // Reuse the strict immutable object whitelist; this does not contact R2.
        $this->signedRead($key);
    }
    // $replace (GA46): a derivative left by an earlier failed browser upload may differ byte-for-byte;
    // the caller guarantees no photo row and no other sender uses the key, so it is replaced.
    public function putFile(string $key,string $path,string $mime,string $sha,bool $attachment=false,bool $replace=false): bool {
        $this->privateKey($key);$size=filesize($path);
        $item=['key'=>$key,'size'=>$size,'mime'=>$mime,'sha256'=>$sha];
        try{$this->verify($item);return false;}
        catch(Aws\S3\Exception\S3Exception $e){if($e->getStatusCode()!==404)throw $e;}
        catch(AppException $e){if(!$replace||$e->category!=='GALLERY_OBJECT_MISMATCH')throw $e;$this->remove($key);}
        $stream=fopen($path,'rb');
        try{
            $this->client->putObject(['Bucket'=>$this->config['bucket'],'Key'=>$key,'Body'=>$stream,'ContentLength'=>$size,
                'ContentType'=>$mime,'ContentMD5'=>base64_encode(hash_file('md5',$path,true)),'Metadata'=>['sha256'=>$sha,'gallery-version'=>'1'],
                'ContentDisposition'=>$attachment?'attachment':'inline','CacheControl'=>'private, max-age=300','IfNoneMatch'=>'*']);
        }catch(Throwable $e){$this->verify($item);}finally{fclose($stream);}
        $this->verify($item);return true;
    }
    // GA51: first bytes of an original (EXIF shooting date) without downloading the whole photo.
    public function readHead(string $key,int $bytes): string {
        $this->privateKey($key);
        return (string)$this->client->getObject(['Bucket'=>$this->config['bucket'],'Key'=>$key,'Range'=>'bytes=0-'.($bytes-1)])['Body'];
    }
    public function fetchFile(string $key,string $path): void {
        $this->privateKey($key);$this->client->getObject(['Bucket'=>$this->config['bucket'],'Key'=>$key,'SaveAs'=>$path]);
    }
    // GA36: stream an original for ZIP building (worker only, write-key client).
    public function openRead(string $key): Psr\Http\Message\StreamInterface {
        $this->privateKey($key);
        return $this->client->getObject(['Bucket'=>$this->config['bucket'],'Key'=>$key,'@http'=>['stream'=>true,'read_timeout'=>60]])['Body'];
    }
    private function archiveKey(string $key): void {
        if(!preg_match('~^family-gallery/archives/[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\.zip$~D',$key))throw new AppException('GALLERY_KEY','ZIP 物件路徑錯誤');
    }
    public function archiveStart(string $key): string {
        $this->archiveKey($key);
        return (string)$this->client->createMultipartUpload(['Bucket'=>$this->config['bucket'],'Key'=>$key,'ContentType'=>'application/zip',
            'ContentDisposition'=>'attachment','CacheControl'=>'private, max-age=300','Metadata'=>['gallery-version'=>'1']])['UploadId'];
    }
    public function archivePart(string $key,string $uploadId,int $number,string $bytes): array {
        $this->archiveKey($key);
        $result=$this->client->uploadPart(['Bucket'=>$this->config['bucket'],'Key'=>$key,'UploadId'=>$uploadId,'PartNumber'=>$number,'Body'=>$bytes,
            'ContentLength'=>strlen($bytes),'ContentMD5'=>base64_encode(md5($bytes,true))]);
        return ['PartNumber'=>$number,'ETag'=>(string)$result['ETag']];
    }
    public function archiveComplete(string $key,string $uploadId,array $parts,int $size): void {
        $this->archiveKey($key);
        $this->client->completeMultipartUpload(['Bucket'=>$this->config['bucket'],'Key'=>$key,'UploadId'=>$uploadId,'MultipartUpload'=>['Parts'=>$parts]]);
        $head=$this->client->headObject(['Bucket'=>$this->config['bucket'],'Key'=>$key]);
        if((int)$head['ContentLength']!==$size)throw new AppException('GALLERY_ARCHIVE_VERIFY','ZIP 上傳後大小不一致');
    }
    public function archiveAbort(string $key,string $uploadId): void {
        $this->archiveKey($key);
        try{$this->client->abortMultipartUpload(['Bucket'=>$this->config['bucket'],'Key'=>$key,'UploadId'=>$uploadId]);}catch(Aws\S3\Exception\S3Exception $e){if($e->getStatusCode()!==404)throw $e;}
    }
    public function remove(string $key): void {
        $this->privateKey($key);$this->client->deleteObject(['Bucket'=>$this->config['bucket'],'Key'=>$key]);
    }
}
