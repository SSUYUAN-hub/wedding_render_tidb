<?php
// 第 4b 批公開 RSVP／報到查詢自動驗收（只限命令列；不部署，不進映像）。
// 執行方式（主機 cmd）：
//   docker cp tests\rsvp_smoke.php wedding-app:/tmp/rsvp_smoke.php
//   docker exec -u www-data wedding-app php /tmp/rsvp_smoke.php
//   docker exec wedding-app rm -f /tmp/rsvp_smoke.php
// - 只在本機示範站執行：www-data、APP_ENV=testing、DB_HOST=wedding-demo-db、DB_NAME=wedding_demo，任一不符即結束、不寫資料。
// - 只使用本次建立的臨時賓客（姓名 T4B<run id>…）；不改既有示範資料。
// - 只輸出固定項目名稱與通過／失敗；不輸出憑證、QR token、電話或原始 HTTP 內容。
// - 結束時（含失敗）以精確姓名＋id 刪除本次建立／送出新增的賓客，並以快照確認其他資料未改動。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const APP_DIR = '/var/www/html/wedding';
const BASE    = 'http://127.0.0.1:8080';
const WID     = 1;

$PASS = 0; $FAIL = 0;
function report(string $name, bool $ok): void {
    global $PASS, $FAIL;
    if ($ok) $PASS++; else $FAIL++;
    echo ($ok ? '通過' : '失敗') . "  {$name}\n";
}
function stop(string $msg): never { fwrite(STDERR, "中止：{$msg}\n"); exit(2); }

if (!function_exists('posix_geteuid')) stop('缺少 posix 擴充');
if ((posix_getpwuid(posix_geteuid())['name'] ?? '') !== 'www-data') stop('必須以 www-data 執行');
require APP_DIR . '/includes/rsvp_ticket.php';
require APP_DIR . '/includes/rate_limit.php';
if (APP_ENV !== 'testing')                    stop('APP_ENV 不是 testing');
if (env_raw('DB_HOST') !== 'wedding-demo-db') stop('DB_HOST 不是本機示範庫');
if (env_raw('DB_NAME') !== 'wedding_demo')    stop('DB_NAME 不是本機示範庫');

$db = getDB();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function http(string $method, string $path, ?array $form = null, array $headers = []): array {
    if (!str_starts_with($path, '/wedding/')) throw new RuntimeException('非預期路徑');
    // 預設帶本站 Origin（模擬瀏覽器）；傳入 'NO-ORIGIN' 標記時刻意不帶（E2 測試用）
    $h = array_values(array_filter($headers, fn ($x) => $x !== 'NO-ORIGIN'));
    $hasOrigin = (bool)array_filter($h, fn ($x) => stripos($x, 'Origin:') === 0);
    if (!$hasOrigin && !in_array('NO-ORIGIN', $headers, true)) $h[] = 'Origin: http://127.0.0.1:8080';
    $body = '';
    if ($form !== null) { $body = http_build_query($form); $h[] = 'Content-Type: application/x-www-form-urlencoded'; }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $h), 'content' => $body,
        'follow_location' => 0, 'max_redirects' => 0, 'ignore_errors' => true, 'timeout' => 15]]);
    $text = @file_get_contents(BASE . $path, false, $ctx);
    $st = 0;
    foreach ($http_response_header ?? [] as $l) if (preg_match('#^HTTP/\S+\s+(\d{3})#', $l, $m)) $st = (int)$m[1];
    $j = json_decode((string)$text, true);
    return ['status' => $st, 'json' => is_array($j) ? $j : null];
}
function phone(): string { return '09' . str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT); }
// 2026-10-19：查姓名改 POST、帶電話（未指定時用隨機電話，等同「名單中沒有相同電話」）
function match_(string $name, array $h = [], ?string $ph = null): array { return http('POST', '/wedding/api/rsvp_match.php', ['name' => $name, 'phone' => $ph ?? phone()], $h); }
function submit(string $name, string $phone, int $id = 0, string $ticket = '', array $extra = [], array $h = []): array {
    $f = $extra + ['name' => $name, 'phone' => $phone, 'count' => '1', 'meal' => 'normal', 'event_type' => 'dinner'];   // $extra 優先
    if ($id) $f['matched_guest_id'] = (string)$id;
    if ($ticket !== '') $f['matched_ticket'] = $ticket;
    return http('POST', '/wedding/rsvp_submit.php', $f, $h)['json'] ?? [];
}
$isReload = fn (array $r) => ($r['ok'] ?? null) === false && ($r['reload'] ?? false) === true;

$run = bin2hex(random_bytes(4));
echo "run id：{$run}\n";
$N = ['one' => "T4B{$run}單", 'two' => "T4B{$run}雙", 'vic' => "T4B{$run}乙", 'none' => "T4B{$run}無", 'exp' => "T4B{$run}期",
      'ex' => "T4B{$run}精", 'by' => "T4B{$run}繞", 'al' => "T4B{$run}已", 'dp' => "T4B{$run}重", 'pz' => "T4B{$run}並"];
$in = implode(',', array_fill(0, count($N), '?'));
$c = $db->prepare("SELECT COUNT(*) FROM guests WHERE name IN ($in)"); $c->execute(array_values($N));
if ((int)$c->fetchColumn() > 0) stop('預定的測試姓名已存在，未做任何變更');

$snap = function () use ($db, $N, $in): string {
    $g = $db->prepare("SELECT * FROM guests WHERE name NOT IN ($in) ORDER BY id"); $g->execute(array_values($N));
    $o = [$g->fetchAll(PDO::FETCH_ASSOC)];
    foreach (['users', '`groups`', 'tables_setup', 'gift_records', 'weddings', 'whos'] as $t) $o[] = $db->query("SELECT * FROM $t ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    return hash('sha256', json_encode($o));
};
$before = $snap();
// 第 4c 批：本測試會大量送出，先清除本機測試來源（127.0.0.1）的 RSVP 計數，結束時再清一次
foreach (['rsvp_submit_ip', 'rsvp_match_ip'] as $sc) rl_reset($sc, '127.0.0.1');
$count = fn () => (int)$db->query('SELECT COUNT(*) FROM guests')->fetchColumn();
$row = function (int $id) use ($db): ?array { $s = $db->prepare('SELECT * FROM guests WHERE id = ?'); $s->execute([$id]); $r = $s->fetch(PDO::FETCH_ASSOC); return $r ?: null; };

$cleanup = function () use ($db, $N, $in, $before, $snap, $run): void {
    static $done = false; if ($done) return; $done = true;
    $ok = true;
    try {
        $s = $db->prepare("SELECT id, name FROM guests WHERE wedding_id = ? AND name IN ($in)");
        $s->execute(array_merge([WID], array_values($N)));
        $del = $db->prepare('DELETE FROM guests WHERE id = ? AND name = ?');
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $del->execute([$r['id'], $r['name']]);
        $ok = $snap() === $before;
    } catch (Throwable) { $ok = false; }
    try { foreach (['rsvp_submit_ip', 'rsvp_match_ip'] as $sc) rl_reset($sc, '127.0.0.1'); } catch (Throwable) {}
    report('清理：臨時賓客已刪除，其他資料未被改動', $ok);
    if (!$ok) echo "殘留檢查：run id {$run}；請以姓名 T4B{$run}* 精確核對\n";
};
register_shutdown_function(function () use ($cleanup) {
    $cleanup();
    global $PASS, $FAIL;
    echo "----\n通過 {$PASS} 項，失敗 {$FAIL} 項\n";
});

try {
    $ins = $db->prepare("INSERT INTO guests (wedding_id, checkin_token, name, rsvp_status, not_in_list, note, headcount) VALUES (?, ?, ?, 'pending', 0, ?, 1)");
    $mk = function (string $n, string $note = '') use ($ins, $db): int { $ins->execute([WID, bin2hex(random_bytes(10)), $n, $note]); return (int)$db->lastInsertId(); };
    $ins2 = $db->prepare("INSERT INTO guests (wedding_id, checkin_token, name, phone, rsvp_status, not_in_list, headcount) VALUES (?, ?, ?, ?, ?, ?, 1)");
    $mk2 = function (string $n, ?string $ph, string $st = 'pending', int $nil = 0) use ($ins2, $db): int {
        $ins2->execute([WID, bin2hex(random_bytes(10)), $n, $ph, $st, $nil]); return (int)$db->lastInsertId(); };
    $one = $mk($N['one']); $twoA = $mk($N['two']); $twoB = $mk($N['two']); $vic = $mk($N['vic']); $exp = $mk($N['exp']);

    // R11 比對回傳：名單欄位不變，另有 ticket
    $m = match_($N['one']);
    $d = $m['json']['data'] ?? [];
    report('R11 比對回傳名單（id、關係）不變且附憑證', ($m['json']['ok'] ?? false) === true && count($d) === 1
        && array_keys($d[0]) === ['id', 'relation_label'] && $d[0]['id'] === $one && is_string($m['json']['ticket'] ?? null));
    $t1 = $m['json']['ticket'] ?? '';

    // R1 唯一同名
    $p1 = phone(); $n0 = $count();
    $r = submit($N['one'], $p1, $one, $t1);
    $g = $row($one);
    report('R1 唯一同名：更新同一筆、回傳 token 相同、未新增', ($r['ok'] ?? false) === true && $g['rsvp_status'] === 'confirmed'
        && $g['phone'] === $p1 && ($r['checkin_token'] ?? '') === $g['checkin_token'] && $count() === $n0);

    // R9 已回覆後同憑證重送
    $r = submit($N['one'], $p1, $one, $t1);
    report('R9 已回覆後重送：不覆寫、回已填寫過', ($r['error'] ?? '') === '您已經填寫過了，如需修改請聯繫新人。' && $count() === $n0);

    // R2 兩筆同名選第二筆
    $m2 = match_($N['two']); $t2 = $m2['json']['ticket'] ?? '';
    $r = submit($N['two'], phone(), $twoB, $t2);
    report('R2 兩筆同名選第二筆：只更新第二筆', ($r['ok'] ?? false) === true && $row($twoB)['rsvp_status'] === 'confirmed'
        && $row($twoA)['rsvp_status'] === 'pending' && $count() === $n0);

    // R3～R6 竄改：一律要求重新載入、不寫入
    $vb = $row($vic);
    $r3 = submit($N['two'], phone(), $vic, $t2);                                   // 合法憑證夾帶別人的 id
    $bad = $t2; $bad[5] = $bad[5] === 'A' ? 'B' : 'A';
    $r4 = submit($N['two'], phone(), $twoA, $bad);                                 // 憑證被改
    $r5 = submit($N['vic'], phone(), $one, $t1);                                   // 姓名與憑證不同
    $r6 = submit($N['vic'], phone(), $vic);                                        // 沒有憑證
    report('R3 合法憑證夾帶別人的 id：要求重新載入', $isReload($r3));
    report('R4 憑證被竄改：要求重新載入', $isReload($r4));
    report('R5 憑證姓名不符：要求重新載入', $isReload($r5));
    report('R6 只送 id 沒有憑證：要求重新載入', $isReload($r6));
    report('R3～R6 皆未寫入：被攻擊者與其他筆不變、筆數不變', $row($vic) === $vb && $row($twoA)['rsvp_status'] === 'pending' && $count() === $n0);

    // R7 到期邊界（命令列指定時間，不經網頁）
    $tk = rsvp_ticket_issue(WID, $N['exp'], [$exp], 1000);
    report('R7 到期邊界：exp 當下通過、exp+1 不通過', rsvp_ticket_verify($tk, WID, $N['exp'], $exp, 1000 + RSVP_TICKET_TTL)
        && !rsvp_ticket_verify($tk, WID, $N['exp'], $exp, 1001 + RSVP_TICKET_TTL));
    $tf = rsvp_ticket_issue(WID, $N['exp'], [$exp], 2000);
    report('R7 簽發時間超前 60 秒以上不通過', !rsvp_ticket_verify($tf, WID, $N['exp'], $exp, 1939) && rsvp_ticket_verify($tf, WID, $N['exp'], $exp, 1940));

    // R8 過期憑證實際送出
    $old = rsvp_ticket_issue(WID, $N['exp'], [$exp], time() - RSVP_TICKET_TTL - 5);
    $eb = $row($exp);
    $r = submit($N['exp'], phone(), $exp, $old);
    report('R8 過期憑證送出：要求重新載入、原筆仍待回覆、未新增', $isReload($r)
        && ($r['error'] ?? '') === '填寫時間已超過 2 小時，請重新整理頁面後再填寫一次' && $row($exp) === $eb && $count() === $n0);

    // R10 0 筆同名：依原邏輯新增名單外
    $mn = match_($N['none']);
    $r = submit($N['none'], phone());
    $s = $db->prepare('SELECT not_in_list FROM guests WHERE name = ?'); $s->execute([$N['none']]);
    report('R10 名單外：比對無憑證、新增一筆不在名單中', ($mn['json']['data'] ?? null) === [] && !isset($mn['json']['ticket'])
        && ($r['ok'] ?? false) === true && $s->fetchColumn() == 1 && $count() === $n0 + 1);

    // R12 報到查詢欄位
    $lk = http('POST', '/wedding/checkin_lookup_submit.php', ['name' => $N['one'], 'phone' => substr($p1, -4)]);
    $keys = array_keys($lk['json']['data'] ?? []);
    report('R12 報到查詢：無 table_name，其餘欄位不變', ($lk['json']['ok'] ?? false) === true && $keys ===
        ['name', 'headcount', 'event_type', 'meal', 'baby_seat', 'mail_invite', 'note', 'checked_in', 'checkin_token']);

    // R13 來源檢查（X1）
    $n1 = $count();
    $a = submit($N['vic'], phone(), 0, '', [], ['Sec-Fetch-Site: cross-site']);
    $b = submit($N['vic'], phone(), 0, '', [], ['Origin: https://evil.example']);
    $cm = match_($N['one'], ['Sec-Fetch-Site: cross-site']);
    report('R13 其他網站發起的送出／比對被拒且未寫入', $isReload($a) && $isReload($b) && $isReload($cm['json'] ?? []) && $count() === $n1);
    $ok = submit($N['vic'] . '', phone(), 0, '', [], ['Sec-Fetch-Site: same-origin', 'Origin: http://127.0.0.1:8080']);
    report('R13 本站來源正常送出', ($ok['ok'] ?? false) === true);   // 名單內 pending 但未帶 id → 依原邏輯新增名單外

    // R14 欄位檢查（X2）
    $n2 = $count(); $fmt = '資料格式不正確，請重新整理後再填寫';
    $e1 = submit($N['none'], phone(), 0, '', ['meal' => 'x']);
    $e2 = submit($N['none'], phone(), 0, '', ['event_type' => 'x']);
    $e3 = submit($N['none'], phone(), 0, '', ['count' => '7', 'count_other' => '100']);
    $e4 = submit($N['none'], phone(), 0, '', ['note' => str_repeat('字', 501)]);
    $e5 = submit($N['none'], phone(), 0, '', ['count' => '7', 'count_other' => '99']);
    report('R14 非法餐食／出席類型／人數 100／備註 501 字被拒且未寫入',
        ($e1['error'] ?? '') === $fmt && ($e2['error'] ?? '') === $fmt && ($e3['error'] ?? '') === $fmt && ($e4['error'] ?? '') === $fmt);
    report('R14 表單允許的最大人數 99 仍可送出', ($e5['ok'] ?? false) === true && $count() === $n2 + 1);

    // R15 來源完整比對（E1）
    $n3 = $count();
    $bads = ['http://127.0.0.1:8081', 'https://127.0.0.1:8080', 'null', 'http://127.0.0.1:8080/x', 'http://u:p@127.0.0.1:8080', 'ftp://127.0.0.1:8080', 'http://127.0.0.1:8080#f'];
    $allR = true;
    foreach ($bads as $o) { if (!$isReload(submit($N['none'], phone(), 0, '', [], ['Origin: ' . $o]))) $allR = false; }
    report('R15 不同 port／協定、null、含路徑／帳密／片段、非 http(s) 的 Origin 皆被拒且未寫入', $allR && $count() === $n3);
    report('R15 預設 port 等價（http:80、https:443）與畸形值判斷',
        wedding_origin_normalize('HTTP://A.example:80') === 'http://a.example' && wedding_origin_normalize('https://a.example:443') === 'https://a.example'
        && wedding_origin_normalize('https://a.example:8443') === 'https://a.example:8443' && wedding_origin_normalize('null') === null
        && wedding_origin_normalize('http:///x') === null && wedding_origin_normalize('http://a b') === null);

    // R16 完全沒有來源標頭（E2）：送出拒絕；查姓名改 POST 後同樣拒絕（2026-10-19）
    $nh = submit($N['none'], phone(), 0, '', [], ['NO-ORIGIN']);
    $gm = match_($N['two'], ['NO-ORIGIN']);
    $gs = match_($N['two'], ['Sec-Fetch-Site: same-origin', 'Origin: http://127.0.0.1:8080']);   // 「雙」仍有一筆待回覆
    $gg = http('GET', '/wedding/api/rsvp_match.php?name=' . rawurlencode($N['two']));
    report('R16 送出時沒有來源標頭被拒且未寫入', $isReload($nh) && $count() === $n3);
    report('R16 查姓名：POST 缺來源資訊被拒、本站來源正常回傳', $isReload($gm['json'] ?? []) && ($gs['json']['ok'] ?? false) === true && count($gs['json']['data'] ?? []) === 1);
    report('R16 查姓名：GET 回 405、不回名單', $gg['status'] === 405 && !isset($gg['json']['data']));

    // R17 備註 500 字可送出
    $e6 = submit($N['none'], phone(), 0, '', ['note' => str_repeat('字', 499) . "x"]);
    report('R17 備註 500 字可送出', ($e6['ok'] ?? false) === true && $count() === $n3 + 1);

    // R18 並行送出（兩個獨立連線、不共用 Cookie）
    $par = function (array $forms): array {
        $mh = curl_multi_init(); $hs = [];
        foreach ($forms as $f) {
            $h = curl_init(BASE . '/wedding/rsvp_submit.php');
            curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER => ['Origin: http://127.0.0.1:8080'], CURLOPT_POSTFIELDS => http_build_query($f)]);
            curl_multi_add_handle($mh, $h); $hs[] = $h;
        }
        do { curl_multi_exec($mh, $act); curl_multi_select($mh); } while ($act > 0);
        $out = [];
        foreach ($hs as $h) { $out[] = json_decode(curl_multi_getcontent($h), true) ?? []; curl_multi_remove_handle($mh, $h); }
        curl_multi_close($mh);
        return $out;
    };
    if (!function_exists('curl_multi_init')) {
        report('R18 並行送出（容器缺 curl 擴充，無法測試）', false);
    } else {
        $n4 = $count(); $pp = phone();
        $base = ['name' => $N['none'], 'phone' => $pp, 'count' => '1', 'meal' => 'normal', 'event_type' => 'dinner'];
        $rr = $par([$base, $base]);
        $oks = count(array_filter($rr, fn ($x) => ($x['ok'] ?? false) === true));
        $dups = count(array_filter($rr, fn ($x) => ($x['error'] ?? '') === '您已經填寫過了，如需修改請聯繫新人。'));
        report('R18 同姓名同電話並行送出：只新增一筆、另一個回已填寫過', $oks === 1 && $dups === 1 && $count() === $n4 + 1);
        $m3 = match_($N['vic']); $tv = $m3['json']['ticket'] ?? ''; $pv = phone();
        $fv = ['name' => $N['vic'], 'phone' => $pv, 'count' => '1', 'meal' => 'normal', 'event_type' => 'dinner',
               'matched_guest_id' => (string)$vic, 'matched_ticket' => $tv];
        $n5 = $count();
        $rv = $par([$fv, $fv]);
        $oks = count(array_filter($rv, fn ($x) => ($x['ok'] ?? false) === true));
        $dups = count(array_filter($rv, fn ($x) => ($x['error'] ?? '') === '您已經填寫過了，如需修改請聯繫新人。'));
        report('R18 同一筆待回覆並行送出：只更新一次、另一個回已填寫過、未新增', $oks === 1 && $dups === 1
            && $row($vic)['rsvp_status'] === 'confirmed' && $row($vic)['phone'] === $pv && $count() === $n5);
    }

    // ===== 2026-10-19 判斷順序：已填寫 → 姓名＋電話精確對應 → 原本姓名比對 =====
    $ALR = '您已經填寫過了，如需修改請聯繫新人。'; $DUP = '您的資料需要新人協助確認，請聯繫新人。';

    // R19 多位同名待回覆、只有一位預填電話相符：自動對應這位（只回傳 1 筆），送出更新這位；重送提示已填寫
    $pe = phone(); $exA = $mk2($N['ex'], $pe); $exB = $mk2($N['ex'], null); $exBb = $row($exB); $n6 = $count();
    $mx = match_($N['ex'], [], $pe); $dx = $mx['json']['data'] ?? [];
    report('R19 精確相符：查姓名只回傳該位（不進選擇頁）並附憑證', ($mx['json']['ok'] ?? false) === true && count($dx) === 1 && $dx[0]['id'] === $exA && is_string($mx['json']['ticket'] ?? null));
    $r = submit($N['ex'], $pe, $exA, $mx['json']['ticket'] ?? '');
    report('R19 預建待回覆且預填相同電話：第一次可完成、更新該位、另一位不變、未新增', ($r['ok'] ?? false) === true
        && $row($exA)['rsvp_status'] === 'confirmed' && $row($exB) === $exBb && $count() === $n6);
    $r = submit($N['ex'], $pe); $mx2 = match_($N['ex'], [], $pe);
    report('R19 第二次（含選「以上都不是我」空 id）：查姓名與送出皆提示已填寫、不新增、另一位不變', ($r['error'] ?? '') === $ALR
        && ($mx2['json']['error'] ?? '') === $ALR && !isset($mx2['json']['data']) && $row($exB) === $exBb && $count() === $n6);

    // R20 嘗試繞過精確對應：送空 id、或帶其他同名者的 id（合法憑證）→ 後端仍只更新精確相符者
    $pb = phone(); $byA = $mk2($N['by'], $pb); $byB = $mk2($N['by'], null); $byBb = $row($byB); $n7 = $count();
    $mb = match_($N['by']);   // 不同電話 → 原本姓名比對：兩位都列出，憑證涵蓋兩位
    $r = submit($N['by'], $pb, $byB, $mb['json']['ticket'] ?? '');
    report('R20 帶其他同名者 id：改更新精確相符者、該同名者不變、未新增', ($r['ok'] ?? false) === true
        && $row($byA)['rsvp_status'] === 'confirmed' && $row($byB) === $byBb && $count() === $n7);
    $pb2 = phone(); $byC = $mk2($N['by'], $pb2); $n7b = $count();
    $r = submit($N['by'], $pb2);   // 空 id
    report('R20 送空 id：仍更新精確相符者、未新增名單外', ($r['ok'] ?? false) === true && $row($byC)['rsvp_status'] === 'confirmed'
        && $row($byB) === $byBb && $count() === $n7b);

    // R21 已回覆（confirmed）／不出席（declined）／名單外的相同姓名＋電話：即使另有同名待回覆也不寫入
    $pa = phone(); $pd = phone(); $pn = phone();
    $mk2($N['al'], $pa, 'confirmed'); $mk2($N['al'], $pd, 'declined'); $mk2($N['al'], $pn, 'pending', 1);
    $alP = $mk2($N['al'], null); $alPb = $row($alP); $n8 = $count(); $allA = true;
    foreach ([$pa, $pd, $pn] as $ph) {
        $ma = match_($N['al'], [], $ph); $ra = submit($N['al'], $ph); $rb = submit($N['al'], $ph, $alP, (match_($N['al'])['json']['ticket'] ?? ''));
        if (($ma['json']['error'] ?? '') !== $ALR || isset($ma['json']['data']) || ($ra['error'] ?? '') !== $ALR || ($rb['error'] ?? '') !== $ALR) $allA = false;
    }
    report('R21 已回覆／不出席／名單外者重送：查姓名與送出皆提示已填寫、同名待回覆者不變、未新增', $allA && $row($alP) === $alPb && $count() === $n8);

    // R22 姓名＋電話都相同的預建待回覆 2 筆（資料重複）：請聯繫新人、不寫入
    $pq = phone(); $dA = $mk2($N['dp'], $pq); $dB = $mk2($N['dp'], $pq); $dAb = $row($dA); $dBb = $row($dB); $n9 = $count();
    $md = match_($N['dp'], [], $pq); $rd = submit($N['dp'], $pq); $rd2 = submit($N['dp'], $pq, $dA, (match_($N['dp'])['json']['ticket'] ?? ''));
    report('R22 精確重複：查姓名與送出皆回請聯繫新人、兩筆不變、未新增', ($md['json']['error'] ?? '') === $DUP && !isset($md['json']['data'])
        && ($rd['error'] ?? '') === $DUP && ($rd2['error'] ?? '') === $DUP && $row($dA) === $dAb && $row($dB) === $dBb && $count() === $n9);

    // R23 同姓名但電話不同、沒有同名待回覆者：不當成已填寫，依原邏輯新增名單外
    $mo = match_($N['one']); $ro = submit($N['one'], phone());
    report('R23 同名不同電話（無待回覆者）：比對 0 筆、新增名單外一筆', ($mo['json']['data'] ?? null) === [] && ($ro['ok'] ?? false) === true && $count() === $n9 + 1);

    // R24 查姓名的輸入檢查：電話格式錯誤／陣列 → 回錯誤訊息，不回名單、不發憑證
    $mp = match_($N['two'], [], '0912');
    $mq = http('POST', '/wedding/api/rsvp_match.php', ['name' => [$N['two']], 'phone' => phone()]);
    report('R24 電話格式錯誤：回原格式錯誤訊息、無名單無憑證', ($mp['json']['ok'] ?? null) === false
        && ($mp['json']['error'] ?? '') === '請輸入正確的手機號碼（09開頭，共10碼數字）' && !isset($mp['json']['data']) && !isset($mp['json']['ticket']));
    report('R24 姓名為陣列：回格式錯誤、無名單', ($mq['json']['ok'] ?? null) === false && !isset($mq['json']['data']));

    // R25 並行：同姓名＋電話兩次送出、各自帶不同同名者 id → 只一次成功、只更新精確相符者
    if (function_exists('curl_multi_init')) {
        $pz = phone(); $zA = $mk2($N['pz'], $pz); $zB = $mk2($N['pz'], null); $zBb = $row($zB); $n10 = $count();
        $tz = match_($N['pz'])['json']['ticket'] ?? '';
        $bz = ['name' => $N['pz'], 'phone' => $pz, 'count' => '1', 'meal' => 'normal', 'event_type' => 'dinner', 'matched_ticket' => $tz];
        $rz = $par([$bz + ['matched_guest_id' => (string)$zA], $bz + ['matched_guest_id' => (string)$zB]]);
        $oks = count(array_filter($rz, fn ($x) => ($x['ok'] ?? false) === true));
        $als = count(array_filter($rz, fn ($x) => ($x['error'] ?? '') === $ALR));
        report('R25 並行送出（不同同名 id）：只一次成功、另一個提示已填寫、只更新精確相符者、未新增', $oks === 1 && $als === 1
            && $row($zA)['rsvp_status'] === 'confirmed' && $row($zB) === $zBb && $count() === $n10);
    } else {
        report('R25 並行送出（容器缺 curl 擴充，無法測試）', false);
    }
} catch (Throwable $e) {
    report('執行過程未發生例外（' . get_class($e) . '）', false);
}

$cleanup();
exit($FAIL === 0 ? 0 : 1);
