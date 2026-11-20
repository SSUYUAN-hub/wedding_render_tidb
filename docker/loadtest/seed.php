<?php
// 壓力測試（P1，2026-11-06 使用者同意）：只在隔離壓測資料庫建立合成資料。
// 由 run_loadtest.ps1 以 docker exec 在壓測網站容器內執行；資料庫設定來自該容器的環境變數。
// 安全檢查：資料庫主機必須是 lt-db、資料庫名稱必須是 wedding_lt，否則拒絕執行。
// 輸出：/tmp/lt_data.json（合成賓客的 id、報到碼、姓名、電話後四碼；不含密碼）。
require '/var/www/html/wedding/includes/db.php';

if (DB_HOST !== 'lt-db' || DB_NAME !== 'wedding_lt') {
    fwrite(STDERR, "目標不是隔離壓測資料庫，拒絕執行\n");
    exit(2);
}
$pass = getenv('LT_PASS');
if (!is_string($pass) || strlen($pass) < 16) {
    fwrite(STDERR, "缺少測試帳號密碼\n");
    exit(2);
}

$db = getDB();
$db->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (['cake_logs','cake_allocations','cake_settings','cake_relation_defaults','cake_extras'] as $cakeTable) $db->exec("DELETE FROM $cakeTable");
foreach (['gift_records', 'guest_logs', 'guests', 'tables_setup', 'budget_items', 'push_subscriptions', 'weddings', 'users', '`groups`', 'whos'] as $t) {
    $db->exec("DELETE FROM $t");
    $db->exec("ALTER TABLE $t AUTO_INCREMENT = 1");
}
$db->exec('SET FOREIGN_KEY_CHECKS=1');

$hash = password_hash($pass, PASSWORD_DEFAULT);

// 組別：1 最高權限（婚禮擁有者用）、2 接待組（報到、賓客、座位、編輯）、3 禮金組（禮金、編輯）
$db->exec("INSERT INTO `groups` (id, name, is_locked, permissions) VALUES
  (1, '最高權限', 1, '{\"guests\":1,\"rsvp\":1,\"seats\":1,\"checkin\":1,\"gift\":1,\"budget\":1,\"account\":1}'),
  (2, '壓測接待組', 0, '{\"guests\":1,\"checkin\":1,\"seats\":1,\"edit\":1}'),
  (3, '壓測禮金組', 0, '{\"gift\":1,\"edit\":1}')");

$u = $db->prepare("INSERT INTO users (name, account, title, group_id, status, email, password, role) VALUES (?,?,?,?, 'active', ?, ?, ?)");
$u->execute(['壓測擁有者', 'lt_owner', '系統管理', 1, 'lt_owner@example.test', $hash, 'admin']);
for ($i = 1; $i <= 16; $i++) {
    $acc = sprintf('lt_s%02d', $i);
    $gift = ($i === 8);               // 第 8 位負責禮金；其餘為接待／座位
    $u->execute([sprintf('壓測人員%02d', $i), $acc, $gift ? '收禮' : '接待', $gift ? 3 : 2, "$acc@example.test", $hash, 'staff']);
}

$db->exec("INSERT INTO weddings (id, owner_id, title, bride, groom, wedding_date, venue, rsvp_enabled, total_budget, note)
  VALUES (1, 1, 'LOADTEST', '壓測新娘', '壓測新郎', '2030-12-31', '壓測會館', 1, 0, '壓力測試合成資料')");

$db->exec("INSERT INTO whos (id, types, main_id, sort_order) VALUES
  (1, '男方', 0, 10), (2, '女方', 0, 20), (3, '同事', 1, 10), (4, '朋友', 2, 10)");

// 桌位：主桌＋30 桌（每桌 12 位）
$t = $db->prepare("INSERT INTO tables_setup (wedding_id, name, capacity, sort_order, is_head_table) VALUES (1, ?, ?, ?, ?)");
$t->execute(['主桌', 12, 0, 1]);
$tableIds = [];
for ($i = 1; $i <= 30; $i++) {
    $t->execute(["第{$i}桌", 12, $i, 0]);
    $tableIds[] = (int)$db->lastInsertId();
}

// 賓客：220 位已確認（1～3 人）、20 位待確認；姓名「壓測賓客NNN」，電話 09 開頭不重複
$g = $db->prepare("INSERT INTO guests (checkin_token, wedding_id, name, phone, relation, relation_type_id, rsvp_status, headcount, meal_pref, note)
  VALUES (?, 1, ?, ?, ?, ?, ?, ?, 'normal', '')");
$out = ['guests' => [], 'tables' => $tableIds];
for ($i = 1; $i <= 240; $i++) {
    $confirmed = $i <= 220;
    $rel = ($i % 2) ? 3 : 4;
    $name = sprintf('壓測賓客%03d', $i);
    $phone = sprintf('09%08d', 10000000 + $i * 37);
    $token = bin2hex(random_bytes(10));
    $hc = 1 + ($i % 3);
    $g->execute([$token, $name, $phone, $rel === 3 ? '男方的同事' : '女方的朋友', $rel, $confirmed ? 'confirmed' : 'pending', $hc]);
    if ($confirmed) {
        $out['guests'][] = ['id' => (int)$db->lastInsertId(), 'token' => $token, 'name' => $name,
                            'tail' => substr($phone, -4), 'side' => $rel === 3 ? '男方' : '女方', 'hc' => $hc];
    }
}
file_put_contents('/tmp/lt_data.json', json_encode($out, JSON_UNESCAPED_UNICODE));
echo "OK 合成資料：賓客 240 位（已確認 220）、桌位 31 桌、測試帳號 17 個\n";
