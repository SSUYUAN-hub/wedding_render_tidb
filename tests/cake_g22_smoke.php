<?php
// G22 本機示範庫整合測試（只限命令列；tests/ 不進網站映像）。
// 執行方式（主機 PowerShell，由使用者執行，代理提供完整指令）：
//   docker cp tests\cake_g22_smoke.php wedding-app:/tmp/cake_g22_smoke.php
//   docker exec -u www-data wedding-app php /tmp/cake_g22_smoke.php
//   docker exec wedding-app rm -f /tmp/cake_g22_smoke.php
// - 只在本機示範站執行：APP_ENV=testing、DB_HOST=wedding-demo-db、DB_NAME=wedding_demo、執行者 www-data、PUSH_ENABLED=false，任一不符即結束、不寫資料。
// - 只用本次建立的臨時組別／帳號／賓客（名稱含 g22t_<run id>）；關係預設盒數先記下原值，結束時（含失敗）還原。
// - 結束時逐筆刪除本次資料，並比對全庫每個資料表所有資料列與測試前完全相同；不輸出密碼或連線資訊。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', '');
const APP_DIR = '/var/www/html/wedding';
function stop(string $m): never { fwrite(STDERR, "中止：$m\n"); exit(2); }
if (!function_exists('posix_geteuid') || (posix_getpwuid(posix_geteuid())['name'] ?? '') !== 'www-data') stop('必須以 www-data 執行');
require APP_DIR . '/includes/db.php';
if (APP_ENV !== 'testing' || env_raw('DB_HOST') !== 'wedding-demo-db' || env_raw('DB_NAME') !== 'wedding_demo' || env_bool('PUSH_ENABLED', true)) stop('不是本機示範站環境');
require APP_DIR . '/includes/auth.php';
require APP_DIR . '/includes/cakes.php';
$db = getDB(); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$has = (int)$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='cake_relation_defaults'")->fetchColumn();
if ($has !== 1) stop('示範庫還沒有 cake_relation_defaults（請先執行 g22_apply.sh local）');

function snapshot(PDO $db): array {
    $out = [];
    foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        if (!preg_match('/^[a-z_]+$/', $t)) stop('資料表名稱異常');
        $ks = $db->query("SHOW KEYS FROM `$t` WHERE Key_name='PRIMARY'")->fetchAll();
        usort($ks, fn($a, $b) => $a['Seq_in_index'] <=> $b['Seq_in_index']);
        $order = $ks ? ' ORDER BY ' . implode(',', array_map(fn($k) => '`' . $k['Column_name'] . '`', $ks)) : '';
        $out[$t] = $db->query("SELECT * FROM `$t`$order")->fetchAll();
    }
    return $out;
}
$PASS = 0; $FAIL = 0;
function ok(bool $c, string $n): void { global $PASS, $FAIL; if ($c) $PASS++; else $FAIL++; echo ($c ? '通過' : '失敗') . "  $n\n"; }
function expect409(callable $f, string $n, int $status = 409): void { try { $f(); ok(false, $n); } catch (CakeError $e) { ok($e->status === $status, $n); } }

$run = bin2hex(random_bytes(4)); echo "run id：g22t_$run\n";
$before = snapshot($db);
$wid = (int)$db->query('SELECT MIN(id) FROM weddings')->fetchColumn();
if (!$wid) stop('示範庫沒有婚禮資料');
$top = $db->query('SELECT t.id FROM whos t JOIN whos c ON c.main_id=t.id WHERE t.main_id=0 GROUP BY t.id HAVING COUNT(*)>=2 ORDER BY t.id LIMIT 1')->fetchColumn();
if (!$top) stop('示範庫沒有含兩個以上子分類的關係，無法測試');
$kids = $db->prepare('SELECT id FROM whos WHERE main_id=? ORDER BY id LIMIT 2'); $kids->execute([$top]); [$kidA, $kidB] = array_map('intval', $kids->fetchAll(PDO::FETCH_COLUMN));
$top = (int)$top;
$otherTop = (int)$db->query("SELECT id FROM whos WHERE main_id=0 AND id<>$top ORDER BY id LIMIT 1")->fetchColumn();
$q = $db->prepare('SELECT whos_id,boxes,updated_at FROM cake_relation_defaults WHERE wedding_id=?'); $q->execute([$wid]); $savedRules = $q->fetchAll();
$hadSettings = (int)$db->query("SELECT COUNT(*) FROM cake_settings WHERE wedding_id=$wid")->fetchColumn();
$gid = $uid = null; $guestIds = [];
try {
    $db->prepare('INSERT INTO `groups`(name,is_locked,permissions) VALUES(?,0,?)')->execute(["g22t_$run", json_encode(['cakes' => true, 'edit' => true, 'checkin' => true, 'guests' => true])]);
    $gid = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO users(name,account,group_id,status,email,password,role) VALUES(?,?,?,'active',?,?,'staff')")
       ->execute(["g22t_$run", "g22t_$run", $gid, "g22t_$run@example.invalid", password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]);
    $uid = (int)$db->lastInsertId();
    $u = $db->query("SELECT id,name,email,password,group_id,role,status FROM users WHERE id=$uid")->fetch();
    $_SESSION = ['user_id' => $uid, 'user_name' => $u['name'], 'group_id' => $gid, 'wedding_id' => $wid, 'account_fp' => wedding_fingerprint($u)];
    ok(cake_can_edit(), '臨時帳號具喜餅編輯權限');
    $snap = fn() => array_map('intval', (array)cake_rules_view($db, $wid)['snapshot']);
    $newGuest = function (string $suffix, ?int $rel, ?int $boxes = null, string $src = 'guests') use ($db, $wid, $run, &$guestIds) {
        $db->beginTransaction();
        $db->prepare("INSERT INTO guests(wedding_id,checkin_token,name,phone,headcount,note,relation,relation_type_id,rsvp_status) VALUES(?,?,?,'',1,'','',?,'pending')")
           ->execute([$wid, bin2hex(random_bytes(10)), "g22t_{$run}_$suffix", $rel]);
        $id = (int)$db->lastInsertId(); $guestIds[] = $id;
        cake_default_for_new_guest($db, $wid, $id, currentUser(), $boxes, $src);
        $db->commit(); return $id;
    };
    $alloc = function (int $id) use ($db, $wid) { $q = $db->prepare('SELECT planned_boxes,received_boxes,version FROM cake_allocations WHERE wedding_id=? AND guest_id=?'); $q->execute([$wid, $id]); $r = $q->fetch(); return array_map(fn($v) => $v === null ? null : (int)$v, $r); };
    $last = function (int $id) use ($db, $wid) { $q = $db->prepare('SELECT source,reason,action,old_value,new_value FROM cake_logs WHERE wedding_id=? AND guest_id=? ORDER BY id DESC LIMIT 1'); $q->execute([$wid, $id]); return $q->fetch(); };

    // 規則：先清空本婚禮規則（結束還原），再設定 top=0、kidB=1、未分類=2
    $current = $snap(); $clear = []; foreach ($current as $k => $v) $clear[(string)$k] = '';
    if ($clear) cake_write($db, $wid, ['rules' => $clear, 'before' => $current], 'rules');
    $r = cake_write($db, $wid, ['rules' => [(string)$top => '0', (string)$kidB => '1', '0' => '2'], 'before' => []], 'rules');
    ok($r['changed'] === 3, '儲存關係預設盒數 3 項並寫入紀錄');
    expect409(fn() => cake_write($db, $wid, ['rules' => [(string)$top => '1'], 'before' => []], 'rules'), '過期的規則快照被擋（409）');
    $a = $newGuest('a', $kidA); ok($alloc($a)['planned_boxes'] === 0 && $last($a)['source'] === 'default', '子分類沿用第一層規則 0 盒');
    $b = $newGuest('b', $kidB); ok($alloc($b)['planned_boxes'] === 1, '子分類本層規則 1 盒');
    $c = $newGuest('c', null);  ok($alloc($c)['planned_boxes'] === 2, '未分類規則 2 盒');
    $d = $newGuest('d', $otherTop ?: null); ok($alloc($d)['planned_boxes'] === ($otherTop ? 1 : 2), '沒有規則的關係用系統預設 1 盒');
    $e = $newGuest('e', $kidA, 4); ok($alloc($e)['planned_boxes'] === 4 && $last($e)['source'] === 'guests', '新增賓客明確指定 4 盒（來源：新增賓客）');
    $f = $newGuest('f', $kidA, 0, 'import'); ok($alloc($f)['planned_boxes'] === 0 && $last($f)['source'] === 'import', '匯入明確 0 盒（來源：匯入賓客）');
    $eff = cake_rule_effective($db, $wid); ok($eff[(string)$kidA]['boxes'] === 0 && $eff['0']['boxes'] === 2, '有效規則表');
    ok(count(cake_history($db, $wid, null, 'stock')) === count(array_filter($before['cake_logs'], fn($l) => (int)$l['wedding_id'] === $wid && $l['guest_id'] === null && $l['action'] === 'stock')), '總數修改紀錄不混入規則紀錄');

    // 批次：b 有實領，未確認不可改；確認後覆寫，實領不變
    $db->prepare('UPDATE cake_allocations SET received_boxes=1,version=version+1 WHERE wedding_id=? AND guest_id=?')->execute([$wid, $b]);
    $items = fn(array $ids, array $conf = []) => array_map(fn($id) => ['id' => $id, 'version' => $alloc($id)['version'], 'confirmed' => in_array($id, $conf, true)], $ids);
    expect409(fn() => cake_write($db, $wid, ['mode' => 'overwrite', 'items' => $items([$c, $b]), 'planned_boxes' => '0'], 'batch'), '有實領未確認時整批被擋');
    ok($alloc($c)['planned_boxes'] === 2, '被擋時沒有寫一半');
    $r = cake_write($db, $wid, ['mode' => 'overwrite', 'items' => $items([$c, $b, $a], [$b]), 'planned_boxes' => '0', 'reason' => '男方依禮俗不發'], 'batch');
    ok($r['changed'] === 2 && $alloc($b)['planned_boxes'] === 0 && $alloc($b)['received_boxes'] === 1, '覆寫 2 組、實際領取不變');
    ok($last($c)['source'] === 'batch' && $last($c)['reason'] === '男方依禮俗不發', '批次說明寫入每組紀錄');
    $n = (int)$db->query("SELECT COUNT(*) FROM cake_logs WHERE user_id=$uid")->fetchColumn();
    cake_write($db, $wid, ['mode' => 'overwrite', 'items' => $items([$a, $c]), 'planned_boxes' => '0'], 'batch');
    ok((int)$db->query("SELECT COUNT(*) FROM cake_logs WHERE user_id=$uid")->fetchColumn() === $n, '同值重送不產生紀錄');
    expect409(fn() => cake_write($db, $wid, ['mode' => 'overwrite', 'items' => [['id' => $a, 'version' => 0]], 'planned_boxes' => '3'], 'batch'), '版本過期被擋（409）');
    $db->prepare('UPDATE cake_allocations SET planned_boxes=NULL,version=version+1 WHERE wedding_id=? AND guest_id=?')->execute([$wid, $d]);
    cake_write($db, $wid, ['mode' => 'fill', 'items' => $items([$a, $d]), 'planned_boxes' => '5'], 'batch');
    ok($alloc($a)['planned_boxes'] === 0 && $alloc($d)['planned_boxes'] === 5, '只補未設定模式不覆蓋既有');

    // 喜餅頁更正實領
    expect409(fn() => cake_write($db, $wid, ['id' => $a, 'version' => $alloc($a)['version'], 'received_boxes' => '1'], 'receive_fix'), '沒有實領紀錄不能由喜餅頁新登記');
    $statsBefore = cake_stats($db, $wid)['received_boxes'];
    $r = cake_write($db, $wid, ['id' => $b, 'version' => $alloc($b)['version'], 'received_boxes' => '0', 'reason' => '誤登'], 'receive_fix');
    ok($alloc($b)['received_boxes'] === 0 && $last($b)['source'] === 'cakes_fix' && $r['stats']['received_boxes'] === $statsBefore - 1, '喜餅頁更正實領並重算統計');
    expect409(fn() => cake_write($db, $wid, ['id' => $b, 'version' => 0, 'received_boxes' => '2'], 'receive_fix'), '實領更正版本過期被擋（409）');

    // G22R2 報到即領取：登記後取消報到會一併清除領取並留下紀錄
    $r = cake_write($db, $wid, ['id' => $c, 'version' => $alloc($c)['version'], 'received_boxes' => '1', 'reason' => ''], 'receive_checkin');
    $ck = (int)$db->query("SELECT checked_in FROM guests WHERE id=$c")->fetchColumn();
    ok($ck === 1 && $alloc($c)['received_boxes'] === 1, '報到同時登記領取');
    $recBefore = cake_stats($db, $wid)['received_boxes'];
    cake_write($db, $wid, ['id' => $c], 'undo_checkin');
    $ck = (int)$db->query("SELECT checked_in FROM guests WHERE id=$c")->fetchColumn();
    ok($ck === 0 && $alloc($c)['received_boxes'] === null && $last($c)['source'] === 'undo' && cake_stats($db, $wid)['received_boxes'] === $recBefore - 1, '取消報到一併清除領取、統計加回並留紀錄');
    expect409(fn() => cake_write($db, $wid, ['id' => $c], 'undo_checkin'), '未報到者不能取消報到（409）');
    // G23 手動加入（非賓客）喜餅對象
    $XS0 = cake_stats($db, $wid);
    $r = cake_write($db, $wid, ['name' => "g22t_{$run}_extra", 'role' => '主持人', 'planned_boxes' => '2', 'note' => ''], 'extra_add');
    $xq = $db->prepare('SELECT id,version FROM cake_extras WHERE wedding_id=? AND name=?'); $xq->execute([$wid, "g22t_{$run}_extra"]); $xr = $xq->fetch(); $xid = (int)$xr['id'];
    $XS1 = cake_stats($db, $wid);
    ok($xid > 0 && $XS1['planned_boxes'] === $XS0['planned_boxes'] + 2 && $XS1['groups_set'] === $XS0['groups_set'] + 1 && $XS1['issue_boxes'] === $XS0['issue_boxes'] + 2 && $XS1['extra_groups'] === $XS0['extra_groups'] + 1, 'G23 手動加入計入已設定與應發放');
    $xrow = null; foreach (cake_rows($db, $wid) as $row) if ($row['id'] === -$xid) $xrow = $row;
    ok($xrow !== null && $xrow['extra'] === true && $xrow['_side'] === 'extra' && $xrow['relation'] === '主持人', 'G23 名單以負數 id 與「手動加入」分組呈現');
    expect409(fn() => cake_write($db, $wid, ['id' => $xid, 'version' => 0, 'received_boxes' => '3'], 'extra_receive'), 'G23 登記領取版本過期被擋（409）');
    cake_write($db, $wid, ['id' => $xid, 'version' => (int)$xr['version'], 'received_boxes' => '3', 'reason' => '多拿一盒'], 'extra_receive');
    $XS2 = cake_stats($db, $wid);
    ok($XS2['received_boxes'] === $XS0['received_boxes'] + 3 && $XS2['issue_boxes'] === $XS0['issue_boxes'] + 3 && $XS2['received_groups'] === $XS0['received_groups'] + 1, 'G23 登記領取（多領）計入實領與應發放');
    $xq->execute([$wid, "g22t_{$run}_extra"]); $xr = $xq->fetch();
    cake_write($db, $wid, ['id' => $xid, 'version' => (int)$xr['version'], 'name' => "g22t_{$run}_extra", 'role' => '婚禮主持人', 'planned_boxes' => '3', 'note' => '代表公司'], 'extra_edit');
    ok(count(cake_history($db, $wid, -$xid)) >= 4, 'G23 每筆異動寫入該對象的紀錄');
    $xq->execute([$wid, "g22t_{$run}_extra"]); $xr = $xq->fetch();
    cake_write($db, $wid, ['id' => $xid, 'version' => (int)$xr['version']], 'extra_delete');
    $XS3 = cake_stats($db, $wid); $sameAsBefore = true; foreach (['planned_boxes', 'groups_set', 'received_boxes', 'issue_boxes', 'unreceived_boxes', 'remaining_total', 'extra_groups'] as $k) if ($XS3[$k] !== $XS0[$k]) $sameAsBefore = false;
    $del = array_values(array_filter(cake_history($db, $wid, null, ['stock', 'extra_delete']), fn($l) => $l['action'] === 'extra_delete'));
    ok($sameAsBefore && $del && str_contains($del[0]['reason'], "g22t_{$run}_extra"), 'G23 刪除後統計加回、刪除紀錄可在總數修改紀錄查到');


    // G22R1 統計：製造一組多領（設定 0、實領 2），核對逐組口徑與全庫重算一致
    $db->prepare('UPDATE cake_allocations SET planned_boxes=0,received_boxes=2,version=version+1 WHERE wedding_id=? AND guest_id=?')->execute([$wid, $a]);
    $st = cake_stats($db, $wid); $ex = ['issue_groups' => 0, 'issue_boxes' => 0, 'received_groups' => 0, 'received_boxes' => 0, 'unreceived_groups' => 0, 'unreceived_boxes' => 0];
    $q = $db->prepare('SELECT a.planned_boxes,a.received_boxes,(g.id IS NOT NULL) AS active FROM cake_allocations a LEFT JOIN guests g ON g.id=a.guest_id AND g.wedding_id=a.wedding_id WHERE a.wedding_id=?'); $q->execute([$wid]);
    foreach ($q->fetchAll() as $row) {
        $p = $row['planned_boxes'] === null ? null : (int)$row['planned_boxes']; $rcv = (int)($row['received_boxes'] ?? 0);
        if ($rcv > 0) { $ex['received_groups']++; $ex['received_boxes'] += $rcv; }
        $give = (int)$row['active'] ? max((int)$p, $rcv) : $rcv;   // G22R4 應發放總數：每組取設定與實領較大者
        if ($give >= 1) { $ex['issue_groups']++; $ex['issue_boxes'] += $give; }
        if (!(int)$row['active']) continue;
        if ((int)$p > $rcv) { $ex['unreceived_groups']++; $ex['unreceived_boxes'] += (int)$p - $rcv; }
    }
    $okStats = true; foreach ($ex as $k => $v) if ($st[$k] !== $v) $okStats = false;
    ok($okStats && $st['issue_boxes'] === $st['received_boxes'] + $st['unreceived_boxes'] && $st['remaining_total'] === $st['total_boxes'] - $st['issue_boxes'], '統計逐組口徑與全庫重算一致（多領不抵扣、無號數相減無錯誤）');
} catch (Throwable $e) {
    ok(false, '未預期錯誤：' . get_class($e) . ' ' . $e->getMessage());
} finally {
    if ($db->inTransaction()) $db->rollBack();
    if ($guestIds) {
        $in = implode(',', array_map('intval', $guestIds));
        $db->exec("DELETE FROM cake_logs WHERE wedding_id=$wid AND guest_id IN ($in)");
        $db->exec("DELETE FROM cake_allocations WHERE wedding_id=$wid AND guest_id IN ($in)");
        $db->exec("DELETE FROM guests WHERE wedding_id=$wid AND id IN ($in)");
    }
    if ($uid) $db->exec("DELETE FROM cake_logs WHERE user_id=$uid");
    $db->prepare('DELETE FROM cake_extras WHERE wedding_id=? AND name LIKE ?')->execute([$wid, "g22t_{$run}%"]);
    $db->prepare('DELETE FROM cake_relation_defaults WHERE wedding_id=?')->execute([$wid]);
    $put = $db->prepare('INSERT INTO cake_relation_defaults(wedding_id,whos_id,boxes,updated_at) VALUES(?,?,?,?)');
    foreach ($savedRules as $r) $put->execute([$wid, $r['whos_id'], $r['boxes'], $r['updated_at']]);
    if (!$hadSettings) $db->exec("DELETE FROM cake_settings WHERE wedding_id=$wid");
    if ($uid) $db->exec("DELETE FROM users WHERE id=$uid");
    if ($gid) $db->exec("DELETE FROM `groups` WHERE id=$gid");
    @session_destroy();
    $after = snapshot($db); $same = true;
    foreach ($before as $t => $rows) if (($after[$t] ?? null) !== $rows) { $same = false; echo "資料表 $t 與測試前不同\n"; }
    ok($same && count($after) === count($before), '清理後全庫每列資料與測試前相同');
    echo "合計：通過 {$PASS}／失敗 {$FAIL}\n";
    exit($FAIL ? 1 : 0);
}
