<?php
// 推播設定：預設停用，只有 PUSH_ENABLED=true 才使用 VAPID 設定。
// 私鑰不放在程式或環境變數內，只存在 VAPID_PRIVATE_KEY_FILE 指定的檔案（Render 用 Secret File）。
// 執行期：任何推播設定問題只記錄並視為停用，不丟例外，避免牽連報到等功能。
// 部署前：bin/check_config.php 呼叫 wp_push_validate(true) 嚴格檢查，失敗即阻止放行。
require_once __DIR__ . '/env.php';

// 檢查推播設定；$strict=true 時另讀取私鑰，以密碼學方式驗證公私鑰配對（不發送、不輸出金鑰）
function wp_push_validate(bool $strict): void
{
    $pub  = env_required('VAPID_PUBLIC_KEY');
    $subj = env_required('VAPID_SUBJECT');
    $file = env_required('VAPID_PRIVATE_KEY_FILE');
    if (!preg_match('/^[A-Za-z0-9_\-]{87}$/', $pub)) {
        throw new ConfigException('CONFIG_INVALID', '設定 VAPID_PUBLIC_KEY 格式不正確');
    }
    if (!str_starts_with($subj, 'mailto:') && !str_starts_with($subj, 'https://')) {
        throw new ConfigException('CONFIG_INVALID', '設定 VAPID_SUBJECT 必須以 mailto: 或 https:// 開頭');
    }
    if (!is_file($file) || !is_readable($file)) {
        throw new ConfigException('CONFIG_INVALID', 'VAPID_PRIVATE_KEY_FILE 指定的檔案不存在或無法讀取');
    }
    if ($strict) wp_push_check_keypair(wp_push_read_private_key($file), $pub);
}

function wp_push_read_private_key(string $file): string
{
    $pem = file_get_contents($file);
    if ($pem === false || !str_contains($pem, 'PRIVATE KEY')) {
        throw new ConfigException('CONFIG_INVALID', 'VAPID 私鑰檔內容格式不正確');
    }
    return $pem;
}

function wp_push_check_keypair(string $pem, string $publicB64url): void
{
    $key = openssl_pkey_get_private($pem);
    while (openssl_error_string() !== false); // 清空 openssl 錯誤佇列，避免殘留訊息
    if ($key === false) throw new ConfigException('CONFIG_INVALID', 'VAPID 私鑰無法解析');
    $d = openssl_pkey_get_details($key);
    if (($d['type'] ?? null) !== OPENSSL_KEYTYPE_EC || ($d['ec']['curve_name'] ?? '') !== 'prime256v1') {
        throw new ConfigException('CONFIG_INVALID', 'VAPID 私鑰必須是 P-256（prime256v1）');
    }
    $raw = "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
    $derived = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    if (!hash_equals($derived, $publicB64url)) {
        throw new ConfigException('CONFIG_INVALID', 'VAPID 公鑰與私鑰不相符');
    }
}

// 執行期判斷：設定有誤只記錄，視為停用
function wp_push_enabled(): bool
{
    static $enabled = null;
    if ($enabled === null) {
        try {
            $enabled = env_bool('PUSH_ENABLED', false);
            if ($enabled) wp_push_validate(false);
        } catch (Throwable $e) {
            wedding_log('PUSH_CONFIG', $e);
            $enabled = false;
        }
    }
    return $enabled;
}

function wp_push_public_key(): string
{
    return wp_push_enabled() ? (string)env_raw('VAPID_PUBLIC_KEY') : '';
}

// 發送時才讀取私鑰
function wp_vapid_config(): array
{
    if (!wp_push_enabled()) throw new LogicException('推播未啟用');
    return [
        'subject'       => env_required('VAPID_SUBJECT'),
        'private_pem'   => wp_push_read_private_key(env_required('VAPID_PRIVATE_KEY_FILE')),
        'public_b64url' => wp_push_public_key(),
    ];
}
