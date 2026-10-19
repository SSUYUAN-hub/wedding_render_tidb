<?php
// 產生測試期間密碼鎖（D1，2026-10-19）的帳號密碼與 Render 用設定（只限命令列；不含任何密碼，可進版控）。
// 用法：php docker/lock/make_site_lock.php <輸出目錄>
// - 帳號固定 wedding；隨機產生 20 字英數密碼；只寫入輸出目錄，不在畫面顯示：
//     site_lock.txt ：帳號與密碼（給參與測試的人）
//     site_lock.env ：SITE_LOCK_HTPASSWD=wedding:<bcrypt>（填入 Render Environment）
// - 輸出目錄已有任一目標檔案時停止，不覆寫。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
function fail(string $m, int $c = 2): never { fwrite(STDERR, $m . "\n"); exit($c); }
$out = rtrim($argv[1] ?? '', '/\\');
if ($out === '' || !is_dir($out) || !is_writable($out)) fail('輸出目錄不存在或不可寫入');
foreach (['site_lock.txt', 'site_lock.env'] as $f) if (file_exists("{$out}/{$f}")) fail("已存在 {$f}，未做任何變更", 3);
$chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
$pw = '';
for ($i = 0; $i < 20; $i++) $pw .= $chars[random_int(0, strlen($chars) - 1)];
$hash = password_hash($pw, PASSWORD_BCRYPT, ['cost' => 10]);
if (!is_string($hash) || !preg_match('/^\$2y\$10\$[.\/A-Za-z0-9]{53}$/', $hash)) fail('雜湊產生失敗');
if (@file_put_contents("{$out}/site_lock.txt", "測試密碼鎖（瀏覽器跳出的帳號密碼視窗）\n帳號：wedding\n密碼：{$pw}\n") === false
 || @file_put_contents("{$out}/site_lock.env", "SITE_LOCK_HTPASSWD=wedding:{$hash}\n") === false) fail('寫入失敗');
echo "已產生 site_lock.txt、site_lock.env（密碼未顯示）\n";
