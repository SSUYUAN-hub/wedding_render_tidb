<?php
// 產生示範庫用的隨機密碼、示範帳號與連線設定（只限命令列）。
// 用法：php docker/demo-db/generate_secrets.php <輸出目錄>
// - 只寫入指定的輸出目錄（應為 private\demo\），不在畫面顯示任何密碼。
// - 輸出目錄已有任一目標檔案時立即停止並回傳非 0，不覆寫，避免與既有示範庫的密碼不一致。
// - 示範密碼一律隨機產生，絕不沿用任何正式密碼。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$out = rtrim($argv[1] ?? '', '/\\');
if ($out === '' || !is_dir($out) || !is_writable($out)) {
    fwrite(STDERR, "輸出目錄不存在或不可寫入\n");
    exit(2);
}

$files = ['db_root_password', 'db_app_password', 'demo_accounts.txt', '02_users.sql', 'demo.env'];
foreach ($files as $f) {
    if (file_exists("{$out}/{$f}")) {
        fwrite(STDERR, "已存在 {$f}：為避免密碼不一致而停止。如需重設，請先依清理流程刪除示範庫容器與其資料卷，再手動刪除舊檔。\n");
        exit(3);
    }
}

// 只用英數字（排除易混淆字元），避免 --env-file 與 SQL 的引號解析問題
function demo_random(int $len): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    $s = '';
    for ($i = 0; $i < $len; $i++) $s .= $chars[random_int(0, strlen($chars) - 1)];
    return $s;
}

function sql_str(?string $v): string
{
    return $v === null ? 'NULL' : "'" . str_replace(["\\", "'"], ["\\\\", "''"], $v) . "'";
}

$rootPass = demo_random(32);
$appPass  = demo_random(32);

// id, 姓名, 登入帳號, 職稱, 組別, 狀態, Email, 電話, 角色
$accounts = [
    [1, '示範管理員', 'demo_admin',   '新人',  1,    'active',  'admin@example.com',   '0900000901', 'admin'],
    [2, '示範接待',   'demo_checkin', '接待',  2,    'active',  'checkin@example.com', '0900000902', 'staff'],
    [3, '示範座位',   'demo_seats',   '座位',  3,    'active',  'seats@example.com',   '0900000903', 'staff'],
    [4, '示範申請者', 'demo_pending', null,    null, 'pending', 'pending@example.com', '0900000904', 'staff'],
];

$rows = [];
$list = ["# 示範登入帳號（僅供本機示範庫，勿用於任何正式環境）", "# 帳號\t密碼\t組別／狀態"];
foreach ($accounts as [$id, $name, $acc, $title, $gid, $status, $email, $phone, $role]) {
    $pw = demo_random(16);
    $rows[] = sprintf('(%d, %s, %s, %s, %s, %s, %s, %s, %s, %s)',
        $id, sql_str($name), sql_str($acc), sql_str($title), $gid === null ? 'NULL' : (string)$gid,
        sql_str($status), sql_str($email), sql_str($phone), sql_str(password_hash($pw, PASSWORD_DEFAULT)), sql_str($role));
    $list[] = "{$acc}\t{$pw}\t" . ($gid === null ? '未分組' : "組別{$gid}") . "／{$status}";
}

$sql = "-- 示範庫帳號（由 generate_secrets.php 產生；含密碼雜湊，不可進版控）\n"
     . "SET NAMES utf8mb4;\n"
     . "INSERT INTO `users` (`id`, `name`, `account`, `title`, `group_id`, `status`, `email`, `phone`, `password`, `role`) VALUES\n"
     . implode(",\n", $rows) . ";\n";

$env = implode("\n", [
    'APP_ENV=testing',
    'APP_DEBUG=false',
    'DB_HOST=wedding-demo-db',
    'DB_PORT=3306',
    'DB_NAME=wedding_demo',
    'DB_USER=wedding_demo',
    "DB_PASS={$appPass}",
    'DB_SSL_CA=',
    'SESSION_FINGERPRINT_KEY=' . demo_random(64),
    'APP_ORIGIN=http://127.0.0.1:8080',
    'PUSH_ENABLED=false',
]) . "\n";

$write = [
    'db_root_password'  => $rootPass,
    'db_app_password'   => $appPass,
    'demo_accounts.txt' => implode("\n", $list) . "\n",
    '02_users.sql'      => $sql,
    'demo.env'          => $env,
];
foreach ($write as $f => $content) {
    if (file_put_contents("{$out}/{$f}", $content) === false) {
        fwrite(STDERR, "寫入 {$f} 失敗\n");
        exit(4);
    }
}
echo "已產生 " . count($write) . " 個檔案（內容未顯示）\n";
exit(0);
