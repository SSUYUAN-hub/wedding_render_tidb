<?php
// 第 4c 批限速自動驗收（只限命令列；不部署，不進映像）。
// 執行方式（主機 cmd）：
//   docker cp tests\ratelimit_smoke.php wedding-app:/tmp/ratelimit_smoke.php
//   docker exec -u www-data wedding-app php /tmp/ratelimit_smoke.php
//   docker exec wedding-app rm -f /tmp/ratelimit_smoke.php
// - 只在本機示範站執行（www-data、testing、wedding-demo-db／wedding_demo、RATE_LIMIT_IP_SOURCE 為 remote_addr），任一不符即結束。
// - 單元測試使用本次專用的計數範圍與命令列指定時間；HTTP 測試使用本次建立的臨時帳號／賓客。
// - 只輸出固定項目名稱與通過／失敗；不輸出密碼、Session、Cookie、計數檔內容。
// - 結束時清除本次建立的帳號／賓客／申請與測試用計數鍵，並比對其他資料未改動。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const APP_DIR = '/var/www/html/wedding';
const BASE    = 'http://127.0.0.1:8080';
const LOGIN   = '/wedding/login.php';
const IP      = '127.0.0.1';

$PASS = 0; $FAIL = 0;
function report(string $n, bool $ok): void { global $PASS, $FAIL; if ($ok) $PASS++; else $FAIL++; echo ($ok ? '通過' : '失敗') . "  {$n}\n"; }
function stop(string $m): never { fwrite(STDERR, "中止：{$m}\n"); exit(2); }

if (!function_exists('posix_geteuid') || (posix_getpwuid(posix_geteuid())['name'] ?? '') !== 'www-data') stop('必須以 www-data 執行');
require APP_DIR . '/includes/rate_limit.php';
if (APP_ENV !== 'testing' || env_raw('DB_HOST') !== 'wedding-demo-db' || env_raw('DB_NAME') !== 'wedding_demo') stop('不是本機示範庫');
if (rate_limit_ip_source() !== 'remote_addr') stop('RATE_LIMIT_IP_SOURCE 不是 remote_addr');
if (!function_exists('curl_multi_init')) stop('缺少 curl 擴充');
$db = getDB();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

final class C {
    public ?string $sid = null;
    public function req(string $m, string $p, ?array $f = null, array $h = []): array {
        if (!str_starts_with($p, '/wedding/')) throw new RuntimeException('path');
        $h[] = 'Origin: http://127.0.0.1:8080';
        if ($this->sid !== null) $h[] = 'Cookie: PHPSESSID=' . $this->sid;
        $body = '';
        if ($f !== null) { $body = http_build_query($f); $h[] = 'Content-Type: application/x-www-form-urlencoded'; }
        $ctx = stream_context_create(['http' => ['method' => $m, 'header' => implode("\r\n", $h), 'content' => $body,
            'follow_location' => 0, 'max_redirects' => 0, 'ignore_errors' => true, 'timeout' => 20]]);
        $t = @file_get_contents(BASE . $p, false, $ctx);
        $st = 0; $loc = null; $retry = null;
        foreach ($http_response_header ?? [] as $l) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $l, $mm)) $st = (int)$mm[1];
            elseif (stripos($l, 'Location:') === 0) $loc = trim(substr($l, 9));
            elseif (stripos($l, 'Retry-After:') === 0) $retry = (int)trim(substr($l, 12));
            elseif (preg_match('/^Set-Cookie:\s*PHPSESSID=([^;]*)(.*)$/i', $l, $mm)) {
                $this->sid = ($mm[1] === '' || $mm[1] === 'deleted' || preg_match('/expires=[^;]*19[0-9]{2}/i', $mm[2])) ? null : $mm[1];
            }
        }
        $j = json_decode((string)$t, true);
        return ['status' => $st, 'loc' => $loc, 'retry' => $retry, 'body' => (string)$t, 'json' => is_array($j) ? $j : null];
    }
    public function loginForm(): array {
        $g = $this->req('GET', LOGIN);
        preg_match('/name="csrf" value="([0-9a-f]{64})"/', $g['body'], $m);
        return ['csrf' => $m[1] ?? ''];
    }
    public function login(string $a, string $p): array { $f = $this->loginForm(); return $this->req('POST', LOGIN, ['account' => $a, 'password' => $p] + $f); }
    public function csrfOf(string $page, string $re): string { $g = $this->req('GET', $page); return preg_match($re, $g['body'], $m) ? $m[1] : ''; }
}

$run = bin2hex(random_bytes(4));
echo "run id：{$run}\n";
$S = "t4c{$run}";            // 單元測試專用範圍前綴
$acc = "t4c_{$run}_u"; $mail = "t4c_{$run}_u@example.invalid";
$gname = "T4C{$run}甲"; $gname2 = "T4C{$run}乙"; $rname = "T4C{$run}丙";
$regAcc = "t4c_{$run}_reg";
$c = $db->prepare('SELECT (SELECT COUNT(*) FROM users WHERE account IN (?, ?) OR email = ?) + (SELECT COUNT(*) FROM guests WHERE name IN (?, ?, ?))');
$c->execute([$acc, $regAcc, $mail, $gname, $gname2, $rname]);
if ((int)$c->fetchColumn() > 0) stop('預定的測試名稱已存在，未做任何變更');

$snap = function () use ($db, $acc, $regAcc, $gname, $gname2, $rname): string {
    $u = $db->prepare('SELECT * FROM users WHERE account NOT IN (?, ?) ORDER BY id'); $u->execute([$acc, $regAcc]);
    $g = $db->prepare('SELECT * FROM guests WHERE name NOT IN (?, ?, ?) ORDER BY id'); $g->execute([$gname, $gname2, $rname]);
    return hash('sha256', json_encode([$u->fetchAll(PDO::FETCH_ASSOC), $g->fetchAll(PDO::FETCH_ASSOC), $db->query('SELECT * FROM `groups` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)]));
};
$before = $snap();
$keys = [];   // 本次用到的 [scope, key]
$httpKeys = function () use ($acc, $gname, $gname2): array {
    $a = rl_norm($acc);
    return [['login_acct_ip', $a . '|' . IP], ['login_acct', $a], ['login_ip', IP], ['fp_acct_ip', $a . '|' . IP], ['fp_acct', $a], ['fp_ip', IP],
            ['lookup_name_ip', rl_norm($gname) . '|' . IP], ['lookup_name_ip', rl_norm($gname2) . '|' . IP],
            ['rsvp_submit_ip', IP], ['rsvp_match_ip', IP], ['register_ip', IP]];
};
$cleanup = function () use ($db, $acc, $regAcc, $gname, $gname2, $rname, $before, $snap, &$keys, $httpKeys, $run): void {
    static $done = false; if ($done) return; $done = true;
    $ok = true;
    try {
        @chmod(RL_DIR, 0700);
        rl_test_set_now(null);
        foreach (array_merge($keys, $httpKeys()) as [$s, $k]) rl_reset($s, $k);
        $u = $db->prepare('SELECT id FROM users WHERE account = ?');
        foreach ([$acc, $regAcc] as $a) {
            $u->execute([$a]);
            foreach ($u->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $db->prepare('DELETE FROM users WHERE id = ? AND account = ?')->execute([$id, $a]);
            }
        }
        $g = $db->prepare('DELETE FROM guests WHERE wedding_id = 1 AND name = ?');
        foreach ([$gname, $gname2, $rname] as $n) $g->execute([$n]);
        $ok = $snap() === $before;
    } catch (Throwable) { $ok = false; }
    report('清理：測試帳號／賓客／計數鍵已清除，其他資料未改動', $ok);
    if (!$ok) echo "殘留檢查：run id {$run}\n";
};
register_shutdown_function(function () use ($cleanup) { $cleanup(); global $PASS, $FAIL; echo "----\n通過 {$PASS} 項，失敗 {$FAIL} 項\n"; });

try {
    // ───── 單元測試（命令列指定時間）─────
    $t0 = 1_000_000;
    $K = function (string $n) use ($S, &$keys) { $keys[] = ["{$S}_{$n}", 'k']; return "{$S}_{$n}"; };
    $tryF = function (string $sc, bool $fail, int $lim = 5, int $win = 900, int $pause = 900): bool {
        $r = rl_begin($sc, 'k', $lim, $win, $pause);
        if (!$r['ok']) return false;
        rl_finish($r['tok'], $fail);
        return true;
    };
    rl_test_set_now($t0);
    $a = $K('a');
    for ($i = 0; $i < 4; $i++) $tryF($a, true);
    $fifthOk = $tryF($a, false);
    report('U1 錯 4 次後第 5 次正確：通過且不暫停', $fifthOk && $tryF($a, true) === true);   // 這一次錯 → 達 5 次 → 暫停
    $r = rl_begin($a, 'k', 5, 900, 900);
    report('U1 第 5 次確認失敗後被暫停（含正確請求）', !$r['ok'] && $r['retry'] === 900);
    rl_test_set_now($t0 + 300);
    $r = rl_begin($a, 'k', 5, 900, 900);
    report('U2 暫停期間被擋且不延長', !$r['ok'] && $r['retry'] === 600);
    rl_test_set_now($t0 + 900);
    report('U2 暫停到期後恢復，且失敗次數已歸零（再錯 4 次仍可用）', $tryF($a, true) && $tryF($a, true) && $tryF($a, true) && $tryF($a, true) && $tryF($a, false));

    $w = $K('w');
    rl_test_set_now($t0);
    for ($i = 0; $i < 4; $i++) $tryF($w, true);
    rl_test_set_now($t0 + 901);
    report('U3 時間窗過後次數歸零', $tryF($w, true) && $tryF($w, true) && $tryF($w, true) && $tryF($w, true) && rl_begin($w, 'k', 5, 900, 900)['ok']);

    $h = $K('h');
    rl_test_set_now($t0);
    $hits = [rl_hit($h, 'k', 3, 60)['ok'], rl_hit($h, 'k', 3, 60)['ok'], rl_hit($h, 'k', 3, 60)['ok']];
    $b4 = rl_hit($h, 'k', 3, 60);
    rl_test_set_now($t0 + 60);
    report('U4 計次型：第 3 次通過、第 4 次被擋、時間窗結束後恢復', $hits === [true, true, true] && !$b4['ok'] && $b4['retry'] === 60 && rl_hit($h, 'k', 3, 60)['ok']);

    $p = $K('p');
    rl_test_set_now($t0);
    $toks = [];
    for ($i = 0; $i < 5; $i++) { $r = rl_begin($p, 'k', 5, 900, 900); if ($r['ok']) $toks[] = $r['tok']; }
    $sixth = rl_begin($p, 'k', 5, 900, 900);
    rl_release($toks[0]);
    $afterRel = rl_begin($p, 'k', 5, 900, 900);
    report('U5 處理中預留占滿名額時拒絕；釋放後可再開始', count($toks) === 5 && !$sixth['ok'] && $afterRel['ok']);
    rl_test_set_now($t0 + RL_PENDING_TTL + 1);
    report('U5 未完成的預留逾時自動清除', rl_begin($p, 'k', 5, 900, 900)['ok']);
    unset($GLOBALS['__rl_open']);   // 單元測試的預留不交給結束時釋放

    $mA = $K('mA'); $mB = $K('mB');
    rl_test_set_now($t0);
    for ($i = 0; $i < 5; $i++) $tryF($mB, true);          // B 已暫停
    for ($i = 0; $i < 4; $i++) $tryF($mA, true);          // A 已錯 4 次
    $all = rl_begin_all([[$mA, 'k', 5, 900, 900], [$mB, 'k', 5, 900, 900]]);
    report('U6 多鍵：其中一鍵暫停時整體被擋，另一鍵未新增失敗或暫停', !$all['ok'] && rl_begin($mA, 'k', 5, 900, 900)['ok']);
    unset($GLOBALS['__rl_open']);

    putenv('RATE_LIMIT_IP_SOURCE=disabled'); $_SERVER['REMOTE_ADDR'] = '10.0.0.9';
    $dis = rl_client_ip();
    putenv('RATE_LIMIT_IP_SOURCE');
    report('U7 RATE_LIMIT_IP_SOURCE=disabled 時不取得 IP（IP 類規則略過）', $dis === null);

    // U9～U11（2026-10-19）：RATE_LIMIT_IP_SOURCE=cf_connecting_ip（Q1＝B：IPv6 /64；Q2＝C：缺失／無效 → unknown＋節流警示）
    putenv('RATE_LIMIT_IP_SOURCE=cf_connecting_ip'); $_SERVER['REMOTE_ADDR'] = '10.0.0.9';
    $cf = function (?string $v): ?string { if ($v === null) unset($_SERVER['HTTP_CF_CONNECTING_IP']); else $_SERVER['HTTP_CF_CONNECTING_IP'] = $v; return rl_client_ip(); };
    report('U9 IPv4 取標頭值、不取連線位址', $cf('203.0.113.7') === '203.0.113.7');
    report('U9 IPv6 縮寫與完整寫法同鍵、同一 /64 同鍵',
        $cf('2001:db8:1:2::5') === '2001:db8:1:2::/64' && $cf('2001:0db8:0001:0002:0000:0000:0000:0005') === '2001:db8:1:2::/64'
        && $cf('2001:db8:1:2:aaaa:bbbb:cccc:dddd') === '2001:db8:1:2::/64');
    report('U9 不同 /64 分鍵', $cf('2001:db8:1:3::5') === '2001:db8:1:3::/64');
    report('U9 IPv4-mapped IPv6 與 IPv4 同鍵', $cf('::ffff:203.0.113.7') === '203.0.113.7');
    $wf = RL_DIR . '/warn_source_missing'; @unlink($wf);
    $t9 = 2000000000; rl_test_set_now($t9);
    report('U10 缺失、清單、亂碼、空白 → unknown（不讀 XFF、不退回連線位址）',
        $cf(null) === 'unknown' && $cf('203.0.113.7, 198.51.100.1') === 'unknown' && $cf('abc') === 'unknown' && $cf('') === 'unknown');
    $w1 = @file_get_contents($wf);
    rl_test_set_now($t9 + 599); $cf(null); $w2 = @file_get_contents($wf);
    rl_test_set_now($t9 + 600); $cf(null); $w3 = @file_get_contents($wf);
    report('U11 警示節流：10 分鐘內只記一次、滿 10 分鐘再記', $w1 === (string)$t9 && $w2 === (string)$t9 && $w3 === (string)($t9 + 600));
    $pu = 'test_unknown_' . bin2hex(random_bytes(3));
    for ($i = 0; $i < 5; $i++) { $tk = rl_begin($pu, $cf(null), 5, 600, 600); if ($tk['ok']) rl_finish($tk['tok'], true, false); }
    report('U11 unknown 共用同一組計數：達門檻後被擋，有效 IP 不受影響', !rl_begin($pu, $cf(null), 5, 600, 600)['ok'] && rl_begin($pu, $cf('203.0.113.7'), 5, 600, 600)['ok']);
    unset($GLOBALS['__rl_open']); rl_reset($pu, 'unknown'); rl_reset($pu, '203.0.113.7'); @unlink($wf);
    unset($_SERVER['HTTP_CF_CONNECTING_IP']); putenv('RATE_LIMIT_IP_SOURCE'); rl_test_set_now($t0);

    rl_test_set_now(null);
    @chmod(RL_DIR, 0500);
    $threw = false;
    try { rl_begin($K('x'), 'k', 5, 900, 900); } catch (RateLimitUnavailable) { $threw = true; }
    @chmod(RL_DIR, 0700);
    report('U8 記錄目錄無法寫入時丟出「無法使用」（不放行）', $threw);

    // ───── HTTP 測試 ─────
    foreach ($httpKeys() as [$s, $k]) rl_reset($s, $k);
    $pw = 'T4c-' . bin2hex(random_bytes(10));
    $gid = (int)$db->query('SELECT id FROM `groups` WHERE is_locked = 0 ORDER BY id LIMIT 1')->fetchColumn();
    $db->prepare("INSERT INTO users (account, password, name, title, group_id, email, role, status) VALUES (?, ?, 'T4C測試', '測試', ?, ?, 'staff', 'active')")
       ->execute([$acc, password_hash($pw, PASSWORD_DEFAULT), $gid, $mail]);
    $okLogin = fn (array $r) => $r['status'] === 302 && $r['loc'] === '/wedding/pages/guests.php';
    $is429 = fn (array $r) => $r['status'] === 429 && ($r['retry'] ?? 0) > 0;

    // L1：錯 4 次＋正確 → 登入成功；再錯 5 次 → 正確也被擋（429＋Retry-After）
    for ($i = 0; $i < 4; $i++) (new C())->login($acc, 'wrong-' . $i);
    $cOk = new C(); $r = $cOk->login($acc, $pw);
    report('H1 登入：錯 4 次後第 5 次正確可登入', $okLogin($r));
    $cOk->req('GET', '/wedding/logout.php');
    for ($i = 0; $i < 5; $i++) (new C())->login($acc, 'wrong-b' . $i);
    $r = (new C())->login($acc, $pw);
    report('H1 登入：連錯 5 次後正確密碼也被擋（429＋Retry-After＋原位置訊息）', $is429($r) && str_contains($r['body'], '嘗試次數過多'));
    foreach ($httpKeys() as [$s, $k]) rl_reset($s, $k);

    // L1 並行：同時 10 個錯誤登入，只處理 5 個
    $hs = []; $mh = curl_multi_init();
    for ($i = 0; $i < 10; $i++) {
        $cc = new C(); $f = $cc->loginForm();
        $hh = curl_init(BASE . LOGIN);
        curl_setopt_array($hh, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Cookie: PHPSESSID=' . $cc->sid, 'Origin: http://127.0.0.1:8080'],
            CURLOPT_POSTFIELDS => http_build_query(['account' => $acc, 'password' => 'par-' . $i] + $f)]);
        curl_multi_add_handle($mh, $hh); $hs[] = $hh;
    }
    do { curl_multi_exec($mh, $act); curl_multi_select($mh); } while ($act > 0);
    $proc = 0; $blk = 0;
    foreach ($hs as $hh) {
        $code = curl_getinfo($hh, CURLINFO_RESPONSE_CODE); $b = (string)curl_multi_getcontent($hh);
        if ($code === 200 && str_contains($b, '帳號或密碼錯誤')) $proc++;
        if ($code === 429) $blk++;
        curl_multi_remove_handle($mh, $hh);
    }
    curl_multi_close($mh);
    report('H2 並行 10 個錯誤登入：只處理 5 個，其餘被擋', $proc === 5 && $blk === 5);
    foreach ($httpKeys() as [$s, $k]) rl_reset($s, $k);

    // L3 忘記密碼：錯 5 次後正確也被擋
    $z = new C(); $t = $z->csrfOf('/wedding/edit.php', '/var CSRF = "([0-9a-f]+)";/');
    for ($i = 0; $i < 5; $i++) $z->req('POST', '/wedding/api/chk_acc.php', ['csrf' => $t, 'action' => 'verify', 'account' => $acc, 'email' => "x{$i}@example.invalid"]);
    $r = $z->req('POST', '/wedding/api/chk_acc.php', ['csrf' => $t, 'action' => 'verify', 'account' => $acc, 'email' => $mail]);
    report('H3 忘記密碼：錯 5 次後正確也被擋（429）', $is429($r) && str_contains($r['json']['error'] ?? '', '嘗試次數過多'));
    foreach ($httpKeys() as [$s, $k]) rl_reset($s, $k);

    // L4 登入後改密碼：目前密碼錯 5 次後被擋
    $u = new C(); $u->login($acc, $pw);
    $t = $u->csrfOf('/wedding/password.php', '/const CSRF = "([0-9a-f]+)";/');
    for ($i = 0; $i < 5; $i++) $u->req('POST', '/wedding/api/change_password.php', ['current_password' => 'bad' . $i, 'new_password' => 'NewPass-12345', 'new_password2' => 'NewPass-12345'], ['X-CSRF-Token: ' . $t]);
    $r = $u->req('POST', '/wedding/api/change_password.php', ['current_password' => $pw, 'new_password' => 'NewPass-12345', 'new_password2' => 'NewPass-12345'], ['X-CSRF-Token: ' . $t]);
    report('H4 改密碼：目前密碼錯 5 次後被擋（429），其他功能仍可用', $is429($r) && $u->req('GET', '/wedding/pages/guests.php')['status'] === 200);
    $keys[] = ['chpw_user', (string)(int)$db->query("SELECT id FROM users WHERE account = " . $db->quote($acc))->fetchColumn()];

    // L6 報到查詢：同姓名錯 4 次＋正確 → 查到；再錯 1 次（累計 5）→ 正確也被擋；其他姓名同 IP 不受影響
    $ins = $db->prepare("INSERT INTO guests (wedding_id, checkin_token, name, phone, rsvp_status, not_in_list, headcount) VALUES (1, ?, ?, ?, 'confirmed', 0, 1)");
    $ins->execute([bin2hex(random_bytes(10)), $gname, '0912345678']);
    $ins->execute([bin2hex(random_bytes(10)), $gname2, '0987654321']);
    $lk = fn (string $n, string $tail) => (new C())->req('POST', '/wedding/checkin_lookup_submit.php', ['name' => $n, 'phone' => $tail]);
    for ($i = 0; $i < 4; $i++) $lk($gname, '000' . $i);
    $r5 = $lk($gname, '5678');
    $lk($gname, '1111');
    $r7 = $lk($gname, '5678');
    $other = $lk($gname2, '4321');
    report('H5 報到查詢：錯 4 次後第 5 次正確可查到', ($r5['json']['ok'] ?? false) === true);
    report('H5 報到查詢：累計錯 5 次後正確也被擋（429＋訊息）', $is429($r7) && str_contains($r7['json']['error'] ?? '', '洽現場工作人員'));
    report('H5 報到查詢：同 IP 其他姓名不受影響', ($other['json']['ok'] ?? false) === true);

    // L7 RSVP 送出：60 次後第 61 次被擋且未寫入（以同姓名同電話重送走完整流程）
    rl_reset('rsvp_submit_ip', IP);
    $sub = fn (string $ph) => (new C())->req('POST', '/wedding/rsvp_submit.php', ['name' => $rname, 'phone' => $ph, 'count' => '1', 'meal' => 'normal', 'event_type' => 'dinner']);
    $first = $sub('0911222333');
    $dupOk = true;
    for ($i = 0; $i < 59; $i++) { $x = $sub('0911222333'); if (($x['json']['error'] ?? '') !== '您已經填寫過了，如需修改請聯繫新人。') $dupOk = false; }
    $cnt = $db->prepare('SELECT COUNT(*) FROM guests WHERE name = ?'); $cnt->execute([$rname]); $n0 = (int)$cnt->fetchColumn();
    $blocked = $sub('0911444555');
    $cnt->execute([$rname]);
    report('H6 RSVP 送出：第 1～60 次正常處理', ($first['json']['ok'] ?? false) === true && $dupOk);
    report('H6 RSVP 送出：第 61 次被擋（429）且未寫入', $is429($blocked) && (int)$cnt->fetchColumn() === $n0 && $n0 === 1);
    rl_reset('rsvp_submit_ip', IP);

    // L8 註冊申請：被退回的不計，成功送出才計
    $rg = new C(); $t = $rg->csrfOf('/wedding/register.php', '/const CSRF = "([0-9a-f]+)";/');
    $bad = 0;
    for ($i = 0; $i < 20; $i++) { $x = $rg->req('POST', '/wedding/api/register.php', ['csrf' => $t, 'action' => 'submit', 'name' => '', 'account' => '', 'password' => 'x', 'email' => 'x', 'phone' => '1']); if ($x['status'] === 422) $bad++; }
    $okReg = $rg->req('POST', '/wedding/api/register.php', ['csrf' => $t, 'action' => 'submit', 'name' => "T4C申請{$run}", 'account' => $regAcc,
        'password' => 'Reg-' . bin2hex(random_bytes(8)), 'email' => "t4c_{$run}_reg@example.invalid", 'phone' => '09' . str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT)]);
    report('H7 註冊申請：20 次被退回不計入，之後成功送出仍可通過', $bad === 20 && ($okReg['json']['ok'] ?? false) === true);

    // 503：記錄目錄無法寫入時，登入回 503「系統忙碌」
    @chmod(RL_DIR, 0500);
    $r = (new C())->login($acc, 'wrong-503');
    @chmod(RL_DIR, 0700);
    report('H8 記錄目錄無法寫入：回 503 系統忙碌（不放行）', $r['status'] === 503 && str_contains($r['body'], '系統忙碌'));
} catch (Throwable $e) {
    @chmod(RL_DIR, 0700);
    report('執行過程未發生例外（' . get_class($e) . '）', false);
}

$cleanup();
exit($FAIL === 0 ? 0 : 1);
