<?php
// 部署前預檢：只允許命令列執行。全部通過輸出 OK 並回傳 0；任何問題輸出分類並回傳非 0。
// 用法：php bin/check_config.php [--show-source]
//   --show-source：只列出各設定的來源（系統／檔案／未設定），不輸出任何值或長度；正式預檢不加此旗標。
// 不連資料庫、不發送推播。不輸出 SESSION_FINGERPRINT_KEY 的值或長度。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../includes/db.php';          // 載入即驗證 APP_ENV、APP_DEBUG 與資料庫設定
require __DIR__ . '/../includes/push_config.php';

$pushOn = env_bool('PUSH_ENABLED', false);
if ($pushOn) wp_push_validate(true);             // 嚴格檢查，含公私鑰配對
session_fingerprint_key();                       // 登入指紋金鑰：缺少或少於 32 字元即失敗（第 4a 批）
app_origin();                                    // 本站網址：RSVP 來源檢查用（第 4b 批）
rate_limit_ip_source();                          // 限速來源 IP 方式；production 必填（第 4c 批）

if (in_array('--show-source', $argv, true)) {
    $keys = ['APP_ENV', 'APP_DEBUG', 'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_CHARSET',
             'DB_SSL_CA', 'SESSION_FINGERPRINT_KEY', 'APP_ORIGIN', 'RATE_LIMIT_IP_SOURCE', 'PUSH_ENABLED', 'VAPID_PUBLIC_KEY', 'VAPID_SUBJECT', 'VAPID_PRIVATE_KEY_FILE'];
    foreach ($keys as $k) echo "{$k}：" . (env_source($k) ?? '未設定') . "\n";
}

$mode = wedding_env_system('APP_ENV') !== null ? '系統' : '檔案';
echo 'OK（APP_ENV=' . APP_ENV . "，讀值模式：{$mode}，推播：" . ($pushOn ? '啟用' : '停用') . "）\n";
exit(0);
