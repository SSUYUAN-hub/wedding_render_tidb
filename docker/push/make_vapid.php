<?php
// 產生新站推播用的 VAPID 金鑰（P-256）。只限命令列；不載入網站程式、不連資料庫、不發送推播、不在畫面顯示私鑰。
// 用法：php docker/push/make_vapid.php <輸出目錄>
// 輸出：vapid_private.pem（私鑰，貼到 Render Secret File）、vapid_public.txt（公鑰一行，填 VAPID_PUBLIC_KEY）
// 任一檔案已存在就停止，不覆寫。
// 自我檢查：從私鑰重新讀回公鑰比對，並用私鑰簽章、以輸出的公鑰驗章，確認兩者確實配對。
// （不載入 includes/push_config.php：它會載入 env.php，需要網站設定與 vendor，產生金鑰不需要這些。
//   上線時容器啟動預檢 bin/check_config.php 仍會用 wp_push_check_keypair() 再檢查一次。）
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
function fail(string $m, int $c = 2): never { fwrite(STDERR, $m . "\n"); exit($c); }
function b64url(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function raw_pub(array $d): string { return "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT); }

$out = rtrim($argv[1] ?? '', '/\\');
if ($out === '' || !is_dir($out) || !is_writable($out)) fail('輸出目錄不存在或不可寫入');
$pemFile = "{$out}/vapid_private.pem";
$pubFile = "{$out}/vapid_public.txt";
foreach ([$pemFile, $pubFile] as $f) if (file_exists($f)) fail('已存在 ' . basename($f) . '，未做任何變更', 3);

$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
if ($key === false || !openssl_pkey_export($key, $pem)) fail('金鑰產生失敗');
$pub = b64url(raw_pub(openssl_pkey_get_details($key)));
if (!preg_match('/^[A-Za-z0-9_\-]{87}$/', $pub)) fail('公鑰格式不正確');

// 檢查一：從 PEM 重新讀回，曲線與公鑰需一致
$k2 = openssl_pkey_get_private($pem);
$d2 = $k2 ? openssl_pkey_get_details($k2) : [];
if (($d2['ec']['curve_name'] ?? '') !== 'prime256v1' || !hash_equals(b64url(raw_pub($d2)), $pub)) fail('自我檢查失敗：私鑰與公鑰不一致');
// 檢查二：私鑰簽章、輸出的公鑰驗章
$spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . base64_decode(strtr($pub, '-_', '+/') . '=');
$pubPem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
$msg = random_bytes(32);
if (!openssl_sign($msg, $sig, $k2, OPENSSL_ALGO_SHA256) || openssl_verify($msg, $sig, $pubPem, OPENSSL_ALGO_SHA256) !== 1) fail('自我檢查失敗：簽章驗證不通過');
while (openssl_error_string() !== false);

$old = umask(0077);
$ok = @file_put_contents($pemFile, $pem) !== false && @file_put_contents($pubFile, $pub . "\n") !== false;
umask($old);
if (!$ok) fail('寫入失敗');
echo "已產生 vapid_private.pem、vapid_public.txt（配對檢查通過；私鑰未顯示）\n";
