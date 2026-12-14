<?php
require_once dirname(__DIR__) . '/env.php';

// Lazy: existing pages never require gallery credentials or tables.
function gallery_config(): array {
    if (!env_bool('GALLERY_ENABLED', false)) {
        throw new ConfigException('GALLERY_DISABLED', '相簿模組尚未啟用');
    }
    $account = env_required('R2_ACCOUNT_ID');
    $bucket = env_required('R2_BUCKET');
    if (!preg_match('/^[a-f0-9]{32}$/D', $account)) {
        throw new ConfigException('GALLERY_CONFIG', 'R2_ACCOUNT_ID 格式錯誤');
    }
    if (!preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/D', $bucket)) {
        throw new ConfigException('GALLERY_CONFIG', 'R2_BUCKET 格式錯誤');
    }
    return ['account_id' => $account, 'bucket' => $bucket,
        'key' => env_required('R2_ACCESS_KEY_ID'), 'secret' => env_required('R2_SECRET_ACCESS_KEY')];
}

// Web upload is the only job that decodes photos (Pillow); keep it separately switchable
// so a small host can run deletes and ZIP jobs without the image-processing memory peak.
function gallery_upload_enabled(): bool {
    return env_bool('GALLERY_UPLOAD_ENABLED', false);
}

function gallery_require_upload(): void {
    if (!gallery_upload_enabled()) throw new ConfigException('GALLERY_WRITE_DISABLED', '網頁上傳照片未啟用，請改用本機匯入');
}

function gallery_writer_config(): array {
    if (!env_bool('GALLERY_WRITE_ENABLED', false)) throw new ConfigException('GALLERY_WRITE_DISABLED', '相簿上傳與刪除尚未啟用');
    if (!env_bool('GALLERY_WORKER_ENABLED', false)) throw new ConfigException('GALLERY_WRITE_DISABLED', '相簿背景處理尚未啟動');
    $config=gallery_config();
    $config['key']=env_required('GALLERY_R2_WRITE_ACCESS_KEY_ID');
    $config['secret']=env_required('GALLERY_R2_WRITE_SECRET_ACCESS_KEY');
    return $config;
}
