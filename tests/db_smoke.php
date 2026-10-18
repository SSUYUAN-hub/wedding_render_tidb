<?php
// 示範庫連線與資料核對（只限命令列）。
// 只輸出固定的檢查名稱與「通過／失敗」；不輸出連線參數、密碼、原始例外或環境變數。任何一項失敗即回傳非 0。
// 預期數字與 docker/demo-db/03_demo_data.sql 檔頭一致。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$fail = 0;
$pass = 0;
function report(string $name, bool $ok, string $detail = ''): void
{
    global $fail, $pass;
    if ($ok) $pass++;
    echo ($ok ? '通過' : '失敗') . "  {$name}" . ($ok || $detail === '' ? '' : "（{$detail}）") . "\n";
    if (!$ok) $fail++;
}

// S1：部署前預檢（子程序；只看結束碼，不轉印其輸出）
exec('php ' . escapeshellarg(__DIR__ . '/../bin/check_config.php') . ' 2>&1', $ignored, $rc);
report('S1 部署前預檢通過', $rc === 0);

require __DIR__ . '/../includes/db.php';

// S2：連線（最多重試 60 秒，避免把資料庫啟動時序誤判為程式失敗）
$db = null;
$deadline = time() + 60;
while (true) {
    try {
        $db = getDB();
        $db->query('SELECT 1')->fetchColumn();
        break;
    } catch (Throwable $e) {
        $db = null;
        if (time() >= $deadline) break;
        sleep(2);
    }
}
report('S2 getDB() 連線並執行 SELECT 1', $db !== null);
if ($db === null) { echo "----\n通過 {$pass} 項，失敗 {$fail} 項（無法連線，其餘略過）\n"; exit(1); }

$one = fn (string $sql): int => (int)$db->query($sql)->fetchColumn();

try {
    // S3：結構
    $tables = $one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()");
    $fks    = $one("SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND constraint_type = 'FOREIGN KEY'");
    report('S3 9 張表、7 個外鍵', $tables === 9 && $fks === 7);

    // S4：核對數字
    $expected = [
        'weddings' => 1, 'users' => 4, 'groups' => 3, 'push_subscriptions' => 0, 'whos' => 15, 'tables_setup' => 6,
        'guests 組數 confirmed' => 11, 'guests 組數 pending' => 7, 'guests 組數 declined' => 2,
        'guests 人數 confirmed' => 22, 'guests 人數 pending' => 8, 'guests 人數 declined' => 3,
        '已報到組數' => 5, '已報到人數' => 11,
        'gift_records 筆數' => 4, 'gift_records.amount 合計' => 13400,
        'budget_items 筆數' => 5, 'budget_items.total_amount 合計' => 458000, 'budget_items.paid_amount 合計' => 163000,
    ];
    $actual = [];
    foreach (['weddings', 'users', 'groups', 'push_subscriptions', 'whos', 'tables_setup'] as $t) {
        $actual[$t] = $one("SELECT COUNT(*) FROM `{$t}`");
    }
    foreach (['confirmed', 'pending', 'declined'] as $s) {
        $actual["guests 組數 {$s}"] = $one("SELECT COUNT(*) FROM guests WHERE wedding_id = 1 AND rsvp_status = '{$s}'");
        $actual["guests 人數 {$s}"] = $one("SELECT COALESCE(SUM(headcount), 0) FROM guests WHERE wedding_id = 1 AND rsvp_status = '{$s}'");
    }
    $actual['已報到組數'] = $one("SELECT COALESCE(SUM(checked_in = 1), 0) FROM guests WHERE wedding_id = 1");
    $actual['已報到人數'] = $one("SELECT COALESCE(SUM(CASE WHEN checked_in = 1 THEN headcount ELSE 0 END), 0) FROM guests WHERE wedding_id = 1");
    $actual['gift_records 筆數'] = $one("SELECT COUNT(*) FROM gift_records WHERE wedding_id = 1");
    $actual['gift_records.amount 合計'] = $one("SELECT COALESCE(SUM(amount), 0) FROM gift_records WHERE wedding_id = 1");
    $actual['budget_items 筆數'] = $one("SELECT COUNT(*) FROM budget_items WHERE wedding_id = 1");
    $actual['budget_items.total_amount 合計'] = $one("SELECT COALESCE(SUM(total_amount), 0) FROM budget_items WHERE wedding_id = 1");
    $actual['budget_items.paid_amount 合計'] = $one("SELECT COALESCE(SUM(paid_amount), 0) FROM budget_items WHERE wedding_id = 1");
    $wrong = array_keys(array_filter($expected, fn ($v, $k) => ($actual[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
    report('S4 核對數字（' . count($expected) . ' 項）', $wrong === [], '不符：' . implode('、', $wrong));

    // S5：資料無重複（不等於已驗證唯一索引的拒絕行為）
    $dupSql = fn (string $t, string $c): string =>
        "SELECT COUNT(*) FROM (SELECT `{$c}` FROM `{$t}` WHERE `{$c}` IS NOT NULL GROUP BY `{$c}` HAVING COUNT(*) > 1) d";
    $dups = [];
    foreach ([['guests', 'checkin_token'], ['users', 'email'], ['users', 'account'], ['users', 'name'], ['users', 'phone']] as [$t, $c]) {
        if ($one($dupSql($t, $c)) !== 0) $dups[] = "{$t}.{$c}";
    }
    report('S5 唯一欄位資料無重複', $dups === [], '重複：' . implode('、', $dups));

    // S6：無孤兒資料
    $orphanChecks = [
        'guests.table_id'          => "SELECT COUNT(*) FROM guests g LEFT JOIN tables_setup t ON t.id = g.table_id WHERE g.table_id IS NOT NULL AND t.id IS NULL",
        'guests.relation_type_id'  => "SELECT COUNT(*) FROM guests g LEFT JOIN whos w ON w.id = g.relation_type_id WHERE g.relation_type_id IS NOT NULL AND w.id IS NULL",
        'gift_records.guest_id'    => "SELECT COUNT(*) FROM gift_records r LEFT JOIN guests g ON g.id = r.guest_id WHERE r.guest_id IS NOT NULL AND g.id IS NULL",
        'whos.main_id'             => "SELECT COUNT(*) FROM whos c LEFT JOIN whos p ON p.id = c.main_id AND p.main_id = 0 WHERE c.main_id <> 0 AND p.id IS NULL",
        'weddings.owner_id'        => "SELECT COUNT(*) FROM weddings w LEFT JOIN users u ON u.id = w.owner_id WHERE u.id IS NULL",
        'users.group_id'           => "SELECT COUNT(*) FROM users u LEFT JOIN `groups` g ON g.id = u.group_id WHERE u.group_id IS NOT NULL AND g.id IS NULL",
        'push_subscriptions.user_id' => "SELECT COUNT(*) FROM push_subscriptions s LEFT JOIN users u ON u.id = s.user_id WHERE u.id IS NULL",
    ];
    $orphans = [];
    foreach ($orphanChecks as $name => $sql) if ($one($sql) !== 0) $orphans[] = $name;
    report('S6 無孤兒資料', $orphans === [], '有孤兒：' . implode('、', $orphans));

    // S7：推播訂閱表為空
    report('S7 push_subscriptions 為 0 筆', $one("SELECT COUNT(*) FROM push_subscriptions") === 0);

    // S8：網站帳號只對本資料庫有權限（以 information_schema 判斷，不讀 SHOW GRANTS 文字）
    $globalPrivs = $one("SELECT COUNT(*) FROM information_schema.USER_PRIVILEGES WHERE PRIVILEGE_TYPE <> 'USAGE'");
    $schemas = $db->query("SELECT DISTINCT REPLACE(TABLE_SCHEMA, '\\\\_', '_') FROM information_schema.SCHEMA_PRIVILEGES")->fetchAll(PDO::FETCH_COLUMN);
    report('S8 帳號權限僅限 wedding_demo', $globalPrivs === 0 && $schemas === ['wedding_demo']);
} catch (Throwable $e) {
    report('執行核對時發生例外', false, get_class($e));
}

echo "----\n通過 {$pass} 項，失敗 {$fail} 項\n";
exit($fail === 0 ? 0 : 1);
