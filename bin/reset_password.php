<?php
// 帳號復原：由主機管理者在命令列重設指定帳號的密碼（第 4a 批）。
// 用法：php bin/reset_password.php <帳號>
// - 只限命令列互動終端；新密碼以隱藏輸入方式輸入兩次，不接受命令列參數、不從管線或檔案讀取。
// - 讀密碼前會確認可以關閉回顯，做不到就拒絕，不改用明文輸入。
// - 取消：輸入時按 Ctrl+C 後再按 Enter，或直接按 Enter（空白）。都在寫入資料庫前處理，並先還原終端。
// - 從外部強制終止（docker kill、kill -9、直接關閉終端視窗）時來不及還原終端；
//   若之後打字不顯示，執行 `stty sane` 或 `reset` 即可恢復。
// - 更新後該帳號所有既有登入因帳號指紋改變而失效。不輸出密碼或雜湊。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function rp_fail(string $msg, int $code = 1): never
{
    fwrite(STDERR, $msg . "\n");
    exit($code);
}

$account = trim((string)($argv[1] ?? ''));
if ($account === '' || count($argv) > 2) rp_fail('用法：php bin/reset_password.php <帳號>（密碼不可放在參數中）', 2);

// ── 讀密碼前的前置檢查：任何一項不成立就拒絕 ──
if (!stream_isatty(STDIN)) rp_fail('需要互動終端機執行（不接受管線或檔案輸入）', 2);
$tty = @fopen('/dev/tty', 'r');
if ($tty === false) rp_fail('無法開啟控制終端 /dev/tty，拒絕執行', 2);

function rp_stty(string $args, ?int &$code = null): string
{
    $out = [];
    exec('stty ' . $args . ' < /dev/tty 2>/dev/null', $out, $code);
    return trim(implode("\n", $out));
}

$code = 1;
$orig = rp_stty('-g', $code);
if ($code !== 0 || $orig === '' || !preg_match('/^[0-9a-fA-F:]+$/', $orig)) {
    rp_fail('無法讀取終端設定（stty 不存在或無法使用），拒絕執行', 2);
}

$restored = false;
$restore = function () use ($orig, &$restored): void {
    if ($restored) return;
    $code = 1;
    rp_stty(escapeshellarg($orig), $code);
    $restored = true; // 不重試，避免重複輸出
    if ($code !== 0) {
        fwrite(STDERR, "警告：終端設定還原失敗；若打字不顯示，請執行 stty sane 或 reset\n");
    }
};
register_shutdown_function($restore); // 保險：正常結束、錯誤結束都會還原

require __DIR__ . '/../includes/db.php';
$db = getDB();
$stmt = $db->prepare("SELECT id, name, status FROM users WHERE account = ? LIMIT 1");
$stmt->execute([$account]);
$u = $stmt->fetch();
if (!$u) rp_fail('找不到這個帳號');

echo "帳號：{$account}\n姓名：{$u['name']}\n狀態：{$u['status']}\n";
echo '確定要重設這個帳號的密碼？輸入 yes 繼續：';
$ans = fgets($tty);
if (trim((string)$ans) !== 'yes') rp_fail('已取消，未做任何變更', 0);

// 讀一行隱藏輸入；回傳 null 代表取消
$readHidden = function (string $prompt) use ($tty, $restore, &$restored): ?string {
    $code = 1;
    rp_stty('-echo -isig', $code);
    if ($code !== 0) {
        $restore();
        rp_fail('無法關閉輸入回顯，拒絕讀取密碼', 2);
    }
    $restored = false;
    echo $prompt;
    $line = fgets($tty);
    $restore();
    echo "\n";
    if ($line === false) return null;
    $line = rtrim($line, "\r\n");
    if ($line === '' || str_contains($line, "\x03") || str_contains($line, "\x1c")) return null;
    return $line;
};

$pw1 = $readHidden('新密碼（至少 8 個字元，輸入不會顯示）：');
if ($pw1 === null) rp_fail('已取消，未做任何變更', 0);
$pw2 = $readHidden('再輸入一次新密碼：');
if ($pw2 === null) rp_fail('已取消，未做任何變更', 0);
if ($pw1 !== $pw2) rp_fail('兩次輸入的密碼不一致，未做任何變更');
if (strlen($pw1) < 8) rp_fail('密碼至少需要 8 個字元，未做任何變更');

$upd = $db->prepare("UPDATE users SET password = ? WHERE id = ?");
$upd->execute([password_hash($pw1, PASSWORD_DEFAULT), (int)$u['id']]);
$pw1 = $pw2 = '';
if ($upd->rowCount() !== 1) rp_fail('更新失敗，請確認帳號狀態後再試');

echo "已更新；此帳號所有既有登入已失效。\n";
exit(0);
