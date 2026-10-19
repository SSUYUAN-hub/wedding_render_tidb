<?php
// 設定載入與錯誤處理。所有入口都會經由 db.php 或 push_config.php 先載入本檔。
//
// 讀值模式（不混用、不猜路徑）：
//   系統模式：系統（Render、Apache、容器）已提供 APP_ENV → 只讀系統設定，完全不讀設定檔。
//   檔案模式：系統沒有 APP_ENV → 必須以系統變數 WEDDING_ENV_FILE 指定設定檔完整路徑；
//             設定檔不可放在專案資料夾內；系統已有的個別值仍優先於檔案值。
// 「系統已定義」包含空字串；必填項目為空字串視為錯誤，選填項目為空字串視為未設定。
// 不提供任何預設帳密；缺值或格式錯誤一律停止。

if (defined('WEDDING_ENV_LOADED')) return;
define('WEDDING_ENV_LOADED', true);

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('html_errors', '0');
ini_set('log_errors', '1');

// 訊息由程式產生、只含設定名稱等安全內容的例外
class AppException extends RuntimeException
{
    public function __construct(public readonly string $category, string $safeMessage)
    {
        parent::__construct($safeMessage);
    }
}

final class ConfigException extends AppException {}

// 統一記錄：只記分類、例外類別、檔名與行號；只有 AppException 才記訊息
// （其他例外的訊息可能含主機名稱、設定原文或訂閱端點）
function wedding_log(string $category, Throwable $e): string
{
    $trace = bin2hex(random_bytes(4));
    $msg = $e instanceof AppException ? ' ' . $e->getMessage() : '';
    error_log(sprintf('[wedding][%s][%s] %s%s @ %s:%d',
        $trace, $category, get_class($e), $msg, basename($e->getFile()), $e->getLine()));
    return $trace;
}

set_exception_handler(function (Throwable $e): void {
    $category = $e instanceof AppException ? $e->category : 'UNCAUGHT';

    // 命令列：輸出分類到 STDERR，回傳非 0（預檢失敗不會被誤判為成功）
    if (PHP_SAPI === 'cli') {
        $msg = $e instanceof AppException ? $e->getMessage() : get_class($e);
        fwrite(STDERR, "[{$category}] {$msg}\n");
        exit(1);
    }

    $trace = wedding_log($category, $e);
    $text = "系統暫時無法處理，請稍後再試（追蹤編號 {$trace}）";
    // 只有驗證通過的 development＋APP_DEBUG=true 才附加分類與位置；任何情況都不輸出訊息原文與堆疊
    if (defined('WEDDING_DEBUG') && WEDDING_DEBUG === true) {
        $text .= sprintf(' [%s %s @ %s:%d]', $category, get_class($e), basename($e->getFile()), $e->getLine());
    }

    if (!headers_sent()) http_response_code(500);
    if (str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/')) {
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => $text, 'data' => null], JSON_UNESCAPED_UNICODE);
        return;
    }
    if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="zh-Hant"><head><meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1.0"><title>系統暫時無法使用</title></head>'
       . '<body style="font-family:sans-serif;text-align:center;padding:48px 16px"><p>'
       . htmlspecialchars($text) . '</p></body></html>';
});

// ── 讀值 ──

// 系統提供的值：getenv() 優先，其次 $_SERVER、$_ENV；未定義回傳 null，空字串照實回傳
function wedding_env_system(string $key): ?string
{
    $v = getenv($key);
    if ($v !== false) return $v;
    foreach ([$_SERVER, $_ENV] as $src) {
        if (array_key_exists($key, $src) && is_string($src[$key])) return $src[$key];
    }
    return null;
}

// 設定檔解析結果（只在檔案模式使用；不寫入任何超全域或 putenv）
function wedding_env_file(?array $set = null): array
{
    static $values = [];
    if ($set !== null) $values = $set;
    return $values;
}

function env_raw(string $key): ?string
{
    $v = wedding_env_system($key);
    if ($v !== null) return $v;
    $file = wedding_env_file();
    return isset($file[$key]) ? (string)$file[$key] : null;
}

// 回傳 '系統'、'檔案' 或 null（供預檢顯示來源）
function env_source(string $key): ?string
{
    if (wedding_env_system($key) !== null) return '系統';
    return isset(wedding_env_file()[$key]) ? '檔案' : null;
}

function env_required(string $key): string
{
    $v = env_raw($key);
    if ($v === null) throw new ConfigException('CONFIG_MISSING', "缺少必要設定：{$key}");
    if (trim($v) === '') throw new ConfigException('CONFIG_MISSING', "必要設定為空：{$key}");
    return $v;
}

function env_optional(string $key): ?string
{
    $v = env_raw($key);
    return ($v === null || trim($v) === '') ? null : $v;
}

function env_bool(string $key, bool $default): bool
{
    $v = env_raw($key);
    if ($v === null) return $default;
    $l = strtolower(trim($v));
    if ($l === 'true') return true;
    if ($l === 'false') return false;
    throw new ConfigException('CONFIG_INVALID', "設定 {$key} 只能是 true 或 false");
}

function env_enum(string $key, array $allowed, ?string $default = null): string
{
    $v = env_raw($key);
    if ($v === null && $default !== null) return $default;
    if ($v === null) throw new ConfigException('CONFIG_MISSING', "缺少必要設定：{$key}");
    if (!in_array($v, $allowed, true)) {
        throw new ConfigException('CONFIG_INVALID', "設定 {$key} 只能是：" . implode(' / ', $allowed));
    }
    return $v;
}

function env_port(string $key): int
{
    $v = env_required($key);
    if (!ctype_digit($v) || (int)$v < 1 || (int)$v > 65535) {
        throw new ConfigException('CONFIG_INVALID', "設定 {$key} 必須是 1–65535 的整數");
    }
    return (int)$v;
}

// 帳號指紋金鑰：只在伺服器端使用；更換此值會讓所有人重新登入一次。
// 只在需要登入的流程與預檢呼叫，公開頁不受影響。
function session_fingerprint_key(): string
{
    $k = env_required('SESSION_FINGERPRINT_KEY');
    if (strlen($k) < 32) {
        throw new ConfigException('CONFIG_INVALID', 'SESSION_FINGERPRINT_KEY 至少需要 32 個字元');
    }
    return $k;
}

// 來源正規化：只接受「協定://主機[:port]」（http／https），含帳密、路徑、查詢、片段或其他格式 → null。
// 預設 port（http:80、https:443）省略，使等價寫法比對相同。
function wedding_origin_normalize(string $o): ?string
{
    $o = strtolower(trim($o));
    if ($o === '' || $o === 'null') return null;
    $p = parse_url($o);
    if (!is_array($p) || !isset($p['scheme'], $p['host']) || !in_array($p['scheme'], ['http', 'https'], true)) return null;
    if (isset($p['user']) || isset($p['pass']) || isset($p['path']) || isset($p['query']) || isset($p['fragment'])) return null;
    if (!preg_match('/^[a-z0-9.\-]+$/', $p['host'])) return null;
    $port = $p['port'] ?? null;
    if (($p['scheme'] === 'http' && $port === 80) || ($p['scheme'] === 'https' && $port === 443)) $port = null;
    return $p['scheme'] . '://' . $p['host'] . ($port !== null ? ':' . $port : '');
}

// 本站網址（APP_ORIGIN，例如 http://127.0.0.1:8080、https://xxx.onrender.com）：只在 RSVP 與預檢呼叫
function app_origin(): string
{
    $raw = rtrim(trim(env_required('APP_ORIGIN')), '/');
    $n = wedding_origin_normalize($raw);
    if ($n === null) {
        throw new ConfigException('CONFIG_INVALID', 'APP_ORIGIN 格式須為 協定://主機[:port]，不可含路徑、帳密或其他內容');
    }
    if (APP_ENV === 'production' && !str_starts_with($n, 'https://')) {
        throw new ConfigException('CONFIG_INVALID', 'production 環境的 APP_ORIGIN 必須是 https');
    }
    return $n;
}

// 限速用來源 IP 的取得方式（第 4c 批）：remote_addr／cf_connecting_ip（2026-10-19）／disabled。
// production 必須明確設定：Render 前方有代理，確認真實來源前應設 disabled（IP 類限制暫不生效）
function rate_limit_ip_source(): string
{
    return APP_ENV === 'production'
        ? env_enum('RATE_LIMIT_IP_SOURCE', ['remote_addr', 'cf_connecting_ip', 'disabled'])
        : env_enum('RATE_LIMIT_IP_SOURCE', ['remote_addr', 'cf_connecting_ip', 'disabled'], 'remote_addr');
}

// ── 載入 ──
(function (): void {
    $root = dirname(__DIR__);
    $autoload = $root . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new ConfigException('CONFIG_MISSING', '缺少 vendor/autoload.php，請先執行 composer install');
    }
    require_once $autoload;

    if (wedding_env_system('APP_ENV') !== null) return; // 系統模式：不讀任何設定檔

    $path = wedding_env_system('WEDDING_ENV_FILE');
    if ($path === null || trim($path) === '') {
        throw new ConfigException('CONFIG_MISSING', '系統未提供 APP_ENV，也未以 WEDDING_ENV_FILE 指定設定檔');
    }
    $real = realpath($path);
    if ($real === false || !is_file($real) || !is_readable($real)) {
        throw new ConfigException('CONFIG_MISSING', 'WEDDING_ENV_FILE 指定的設定檔不存在或無法讀取');
    }
    $norm = fn (string $p): string => rtrim(strtolower(str_replace('\\', '/', $p)), '/');
    $rootReal = realpath($root);
    if ($rootReal !== false && str_starts_with($norm($real), $norm($rootReal) . '/')) {
        throw new ConfigException('CONFIG_INVALID', '設定檔不可放在網站專案資料夾內');
    }
    try {
        $values = Dotenv\Dotenv::createArrayBacked(dirname($real), basename($real))->load();
    } catch (Throwable $e) {
        // 解析錯誤訊息可能含設定原文：不記錄、不輸出
        throw new ConfigException('DOTENV_PARSE', '設定檔格式錯誤（為保護機密，不顯示錯誤原文）');
    }
    wedding_env_file($values);
})();

// ── 執行環境：全部驗證通過後才設定除錯旗標 ──
(function (): void {
    $env = env_enum('APP_ENV', ['development', 'testing', 'production']);
    $debug = env_bool('APP_DEBUG', false);
    if ($debug && $env !== 'development') {
        throw new ConfigException('CONFIG_INVALID', 'APP_DEBUG 只能在 development 環境開啟');
    }
    define('APP_ENV', $env);
    define('WEDDING_DEBUG', $debug); // 例外處理器只認這個常數
})();
