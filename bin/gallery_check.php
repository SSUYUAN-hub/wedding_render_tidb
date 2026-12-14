<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/includes/gallery/r2.php';
try {
    $storage = new GalleryR2(gallery_config());
    $storage->probe();
    echo "R2 指定貯體連線與物件列舉檢查通過（未輸出金鑰／端點／照片名稱）\n";
} catch (Throwable $e) {
    fwrite(STDERR, "R2 檢查未通過：請核對本機設定、指定貯體權限及網路；未輸出原始錯誤\n");
    exit(1);
}
