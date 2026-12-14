<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/includes/gallery/r2.php';
require_once dirname(__DIR__) . '/includes/gallery/import.php';
try {
    $args = getopt('', ['manifest:', 'apply']);
    if (!isset($args['manifest']) || !is_string($args['manifest'])) throw new AppException('GALLERY_USAGE', '用法：--manifest 專案外清單路徑 [--apply]；預設回滾不保存');
    $rows = gallery_manifest($args['manifest']);
    $storage = new GalleryR2(gallery_config());
    require_once dirname(__DIR__) . '/includes/db.php';
    $r = gallery_import(getDB(), $rows, [$storage, 'verify'], array_key_exists('apply', $args));
    echo ($r['applied'] ? '匯入完成' : 'DRY RUN：交易已回滾，未保存') . "：新增 {$r['added']} 張，已有 {$r['existing']} 張，相簿 {$r['albums']} 本\n";
} catch (Throwable $e) {
    if ($e instanceof AppException) fwrite(STDERR, $e->getMessage() . "\n");
    else fwrite(STDERR, "匯入失敗，交易已回滾；請核對資料表、物件與設定，未輸出原始例外\n");
    exit(1);
}
