<?php
// 人工驗收用：建立／刪除兩位同名的待回覆測試賓客（只限命令列；不部署）。
//   docker cp tests\rsvp_fixture.php wedding-app:/tmp/rsvp_fixture.php
//   docker exec -u www-data wedding-app php /tmp/rsvp_fixture.php create
//   （測試完）docker exec -u www-data wedding-app php /tmp/rsvp_fixture.php delete <代碼>
// - 只在本機示範站執行（www-data、testing、wedding-demo-db／wedding_demo），任一不符即結束。
// - create 記錄兩筆精確 id、姓名與建立時間於容器 /tmp/rsvp_fixture_<代碼>.json。
// - delete 只刪：該兩筆精確 id＋姓名，以及「同一精確姓名、建立時間不早於 create」的回覆（含選「以上都不是我」新增者）。
//   記錄檔遺失時只印出精確姓名與符合的 id 清單，不自動刪除。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
function stop(string $m, int $c = 2): never { fwrite(STDERR, "中止：{$m}\n"); exit($c); }

if (!function_exists('posix_geteuid') || (posix_getpwuid(posix_geteuid())['name'] ?? '') !== 'www-data') stop('必須以 www-data 執行');
require '/var/www/html/wedding/includes/db.php';
if (APP_ENV !== 'testing' || env_raw('DB_HOST') !== 'wedding-demo-db' || env_raw('DB_NAME') !== 'wedding_demo') stop('不是本機示範庫');
$db = getDB();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$cmd = $argv[1] ?? '';

if ($cmd === 'create') {
    $code = strtoupper(bin2hex(random_bytes(3)));
    $name = "測試同名{$code}";
    $c = $db->prepare('SELECT COUNT(*) FROM guests WHERE name = ?'); $c->execute([$name]);
    if ((int)$c->fetchColumn() > 0) stop('姓名已存在，未做任何變更');
    $now = $db->query('SELECT NOW()')->fetchColumn();
    $ins = $db->prepare("INSERT INTO guests (wedding_id, checkin_token, name, rsvp_status, not_in_list, headcount) VALUES (1, ?, ?, 'pending', 0, 1)");
    $ids = [];
    for ($i = 0; $i < 2; $i++) { $ins->execute([bin2hex(random_bytes(10)), $name]); $ids[] = (int)$db->lastInsertId(); }
    file_put_contents("/tmp/rsvp_fixture_{$code}.json", json_encode(['name' => $name, 'ids' => $ids, 'created' => $now], JSON_UNESCAPED_UNICODE));
    echo "已建立兩位待回覆賓客，姓名：{$name}\n測試完成後執行：php /tmp/rsvp_fixture.php delete {$code}\n";
    exit(0);
}

if ($cmd === 'delete') {
    $code = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $argv[2] ?? ''));
    if (strlen($code) !== 6) stop('請提供 create 時顯示的 6 碼代碼');
    $file = "/tmp/rsvp_fixture_{$code}.json";
    $name = "測試同名{$code}";
    if (!is_file($file)) {
        $s = $db->prepare('SELECT id FROM guests WHERE name = ?'); $s->execute([$name]);
        echo "找不到記錄檔，未刪除任何資料。姓名「{$name}」目前的 id：" . implode('、', $s->fetchAll(PDO::FETCH_COLUMN)) . "\n";
        exit(1);
    }
    $rec = json_decode(file_get_contents($file), true);
    if (($rec['name'] ?? '') !== $name) stop('記錄檔內容不符，未刪除');
    $del = $db->prepare('DELETE FROM guests WHERE id = ? AND name = ?');
    $n = 0;
    foreach ($rec['ids'] as $id) { $del->execute([(int)$id, $name]); $n += $del->rowCount(); }
    $s = $db->prepare('SELECT id FROM guests WHERE name = ? AND created_at >= ?'); $s->execute([$name, $rec['created']]);
    foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $id) { $del->execute([(int)$id, $name]); $n += $del->rowCount(); }
    unlink($file);
    echo "已刪除 {$n} 筆（姓名：{$name}）\n";
    exit(0);
}

stop('用法：php rsvp_fixture.php create | delete <代碼>');
