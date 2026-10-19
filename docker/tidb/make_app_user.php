<?php
// 產生 TiDB「網站執行帳號」的建立 SQL 與 Render 用連線設定（只限命令列；不含任何密碼）。
// 用法：php docker/tidb/make_app_user.php <管理連線設定 admin.cnf> <資料庫名稱> <輸出目錄>
// - 從 admin.cnf 讀出 host 與管理帳號的前綴（TiDB Starter 帳號格式為「前綴.帳號」），網站帳號為「前綴.wedding_app」。
// - 隨機產生 32 字元英數密碼，只寫入輸出目錄的兩個檔案，不在畫面顯示：
//     create_app_user.sql：建立網站帳號，只對該資料庫有 SELECT／INSERT／UPDATE／DELETE
//     render_db.env     ：DB_HOST／DB_PORT／DB_NAME／DB_USER／DB_PASS，供手動填入 Render Environment
// - 輸出目錄已有任一目標檔案時停止，不覆寫。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
function fail(string $m, int $c = 2): never { fwrite(STDERR, $m . "\n"); exit($c); }

[$cnf, $db, $out] = [$argv[1] ?? '', $argv[2] ?? '', rtrim($argv[3] ?? '', '/\\')];
if (!is_readable($cnf)) fail('讀不到 admin.cnf');
if (!preg_match('/^[A-Za-z0-9_]+$/', $db)) fail('資料庫名稱只能是英數字與底線');
if ($out === '' || !is_dir($out) || !is_writable($out)) fail('輸出目錄不存在或不可寫入');
foreach (['create_app_user.sql', 'render_db.env'] as $f) if (file_exists("{$out}/{$f}")) fail("已存在 {$f}，未做任何變更", 3);

$ini = @parse_ini_file($cnf, true, INI_SCANNER_RAW);
$c = $ini['client'] ?? null;
if (!is_array($c) || empty($c['host']) || empty($c['user'])) fail('admin.cnf 缺少 [client] 的 host 或 user');
$host = trim($c['host'], " \"'");
$user = trim($c['user'], " \"'");
$port = trim($c['port'] ?? '4000', " \"'");
if (!str_contains($user, '.')) fail('管理帳號沒有「前綴.」格式，請確認是 TiDB Starter 的帳號');
$prefix = substr($user, 0, strpos($user, '.'));
if (!preg_match('/^[A-Za-z0-9]+$/', $prefix) || !preg_match('/^[A-Za-z0-9.\-]+$/', $host) || !ctype_digit($port)) fail('admin.cnf 的 host／user／port 格式不正確');

$chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
$pw = '';
for ($i = 0; $i < 32; $i++) $pw .= $chars[random_int(0, strlen($chars) - 1)];
$app = "{$prefix}.wedding_app";

$sql = "-- 網站執行帳號（由 make_app_user.php 產生；含密碼，不可進版控）\n"
     . "CREATE USER '{$app}'@'%' IDENTIFIED BY '{$pw}';\n"
     . "GRANT SELECT, INSERT, UPDATE, DELETE ON `{$db}`.* TO '{$app}'@'%';\n";
$env = "DB_HOST={$host}\nDB_PORT={$port}\nDB_NAME={$db}\nDB_USER={$app}\nDB_PASS={$pw}\n";
if (@file_put_contents("{$out}/create_app_user.sql", $sql) === false || @file_put_contents("{$out}/render_db.env", $env) === false) fail('寫入失敗');
echo "已產生 create_app_user.sql、render_db.env（網站帳號：前綴.wedding_app；密碼未顯示）\n";
