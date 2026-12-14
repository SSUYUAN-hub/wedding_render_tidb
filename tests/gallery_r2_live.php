<?php
// Explicit live verification. Secrets/URLs/photo names must never be printed.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/includes/gallery/r2.php';
require dirname(__DIR__) . '/includes/gallery/import.php';
try {
    $rows = gallery_manifest('/sample/manifest.jsonl');
    if (count($rows) !== 20 || count(array_unique(array_column($rows, 'album_id'))) !== 2) {
        throw new RuntimeException('unexpected sample scope');
    }
    $storage = new GalleryR2(gallery_config());
    foreach ($rows as $r) foreach ($r['files'] as $item) $storage->verify($item);
    echo "PASS website read-only token: all 60 R2 object sizes, MIME and SHA256 markers match\n";
    $selected = [];
    foreach ($rows as $r) if (!isset($selected[$r['album_id']])) $selected[$r['album_id']] = $r;
    foreach ($selected as $r) {
        $previewUrl = $storage->signedRead($r['files']['preview']['key'], 300);
        $previewHash = hash_init('sha256'); $previewBytes = 0;
        $previewCurl = curl_init($previewUrl);
        curl_setopt_array($previewCurl, [CURLOPT_CONNECTTIMEOUT=>15, CURLOPT_TIMEOUT=>180,
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_WRITEFUNCTION=>function($c, $data)use($previewHash,&$previewBytes){
                hash_update($previewHash,$data);$previewBytes+=strlen($data);return strlen($data);
            }]);
        $previewOk=curl_exec($previewCurl);$previewStatus=curl_getinfo($previewCurl,CURLINFO_HTTP_CODE);curl_close($previewCurl);
        if(!$previewOk||$previewStatus!==200||$previewBytes!==$r['files']['preview']['size']
            ||!hash_equals($r['files']['preview']['sha256'],hash_final($previewHash)))throw new RuntimeException('preview download integrity');
        echo "PASS preview signed download SHA256 matches generated file (one sample per album)\n";
        $url = $storage->signedRead($r['files']['original']['key'], 300, $r['original_name']);
        $hash = hash_init('sha256'); $bytes = 0;
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_CONNECTTIMEOUT=>15, CURLOPT_TIMEOUT=>180,
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_WRITEFUNCTION=>function($c, $data)use($hash,&$bytes){
                hash_update($hash,$data);$bytes+=strlen($data);return strlen($data);
            }]);
        $ok = curl_exec($curl); $status = curl_getinfo($curl,CURLINFO_HTTP_CODE); curl_close($curl);
        if (!$ok || $status !== 200 || $bytes !== $r['files']['original']['size']
            || !hash_equals($r['sha256'], hash_final($hash))) throw new RuntimeException('download integrity');
        echo "PASS original download SHA256 matches source (one sample per album)\n";
        $unsigned = explode('?', $url, 2)[0];
        $curl = curl_init($unsigned);
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>30,CURLOPT_FOLLOWLOCATION=>false]);
        $errorBody=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_HTTP_CODE);curl_close($curl);
        // R2's S3 endpoint can reject a missing signature as 400 InvalidArgument.
        // Signed GET above proves that this exact resource is valid and readable with authorization.
        libxml_use_internal_errors(true);
        $xml=simplexml_load_string(is_string($errorBody)?$errorBody:'',SimpleXMLElement::class,LIBXML_NONET);
        $code=(string)($xml->Code??'');libxml_clear_errors();
        if(!in_array($status,[401,403,404],true)&&!($status===400&&$code==='InvalidArgument')) throw new RuntimeException('unsigned S3 endpoint check');
        echo "PASS unsigned S3 URL does not return photo (HTTP ",$status,")\n";
    }
    if (getenv('GA1_ISOLATED_TEST') === 'yes') {
        if (getenv('DB_HOST') !== 'wedding-demo-db') throw new RuntimeException('unsafe test DB');
        $db = new PDO('mysql:host=wedding-demo-db;dbname=wedding_demo;charset=utf8mb4', 'root',
            trim(file_get_contents('/run/secrets/test-root')), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
        // This container is fresh, reachable only through our dedicated test network.
        $db->exec('CREATE TABLE weddings (id INT PRIMARY KEY)'); $db->exec('INSERT INTO weddings VALUES (1)');
        $db->exec(file_get_contents('/source/docker/migrations/20261212_gallery_schema.sql'));
        $preview = gallery_import($db,$rows,[$storage,'verify'],false);
        if($preview['added']!==20 || (int)$db->query('SELECT COUNT(*) FROM gallery_photos')->fetchColumn()!==0) throw new RuntimeException('dry run writes');
        $first = gallery_import($db,$rows,[$storage,'verify'],true);
        $again = gallery_import($db,$rows,[$storage,'verify'],true);
        if($first['added']!==20||$again['added']!==0||$again['existing']!==20) throw new RuntimeException('idempotency');
        if((int)$db->query("SELECT COUNT(*) FROM gallery_albums WHERE status<>'draft'")->fetchColumn()!==0) throw new RuntimeException('published');
        echo "PASS live R2 + disposable DB: dry-run rollback, 20 added, repeat adds 0; two draft albums\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR,"Live verification failed (".get_class($e)."); original error and sensitive values suppressed\n");
    exit(1);
}
