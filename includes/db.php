<?php
require_once __DIR__ . '/env.php';
date_default_timezone_set('Asia/Taipei');

// 連線設定一律來自環境變數；載入時驗證格式，錯誤即停止，不回退任何舊值
(function (): void {
    $host = env_required('DB_HOST');
    if (!preg_match('/^[A-Za-z0-9.\-]+$/', $host)) {
        throw new ConfigException('CONFIG_INVALID', '設定 DB_HOST 格式不正確');
    }
    $name = env_required('DB_NAME');
    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        throw new ConfigException('CONFIG_INVALID', '設定 DB_NAME 格式不正確');
    }
    $ca = env_optional('DB_SSL_CA');
    if ($ca !== null && !is_readable($ca)) {
        throw new ConfigException('CONFIG_INVALID', 'DB_SSL_CA 指定的憑證檔不存在或無法讀取');
    }
    if (APP_ENV === 'production' && $ca === null) {
        throw new ConfigException('CONFIG_MISSING', 'production 環境必須設定 DB_SSL_CA');
    }
    // 密碼必須有設定項目；只有 development 允許空密碼（XAMPP 預設 root 無密碼）
    $pass = env_raw('DB_PASS');
    if ($pass === null) throw new ConfigException('CONFIG_MISSING', '缺少必要設定：DB_PASS');
    if (APP_ENV !== 'development' && trim($pass) === '') {
        throw new ConfigException('CONFIG_MISSING', '非 development 環境的 DB_PASS 不可為空');
    }

    define('DB_HOST', $host);
    define('DB_PORT', env_port('DB_PORT'));
    define('DB_NAME', $name);
    define('DB_USER', env_required('DB_USER'));
    define('DB_CHARSET', env_enum('DB_CHARSET', ['utf8mb4'], 'utf8mb4'));
    define('DB_SSL_CA', $ca);
})();

// GA50：$reconnect 供背景程序在連線被資料庫中斷後重新連線。
function getDB(bool $reconnect = false): PDO {
    static $pdo = null;
    if ($reconnect) $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', DB_HOST, DB_PORT, DB_NAME, DB_CHARSET);
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            // GA50：連不上資料庫時 5 秒內回錯誤，不讓網頁請求卡住、處理程序堆積
            PDO::ATTR_TIMEOUT            => 5,
        ];
        if (DB_SSL_CA !== null) {
            $options[PDO::MYSQL_ATTR_SSL_CA] = DB_SSL_CA;
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
        }
        try {
            // 密碼不存成常數，只在建立連線時讀取
            $pdo = new PDO($dsn, DB_USER, (string)env_raw('DB_PASS'), $options);
            $pdo->exec("SET time_zone = '+08:00'");
        } catch (PDOException $e) {
            // 不帶原始訊息（可能含主機名稱）
            throw new AppException('DB_CONNECT', '資料庫連線失敗');
        }
    }
    return $pdo;
}
