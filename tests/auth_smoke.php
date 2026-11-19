<?php
// 第 4a 批登入／密碼自動驗收（只限命令列；不部署，不進映像）。
// 執行方式（主機 cmd）：
//   docker cp tests\auth_smoke.php wedding-app:/tmp/auth_smoke.php
//   docker exec -u www-data wedding-app php /tmp/auth_smoke.php
//   docker exec wedding-app rm -f /tmp/auth_smoke.php
// - 只在本機示範站執行：APP_ENV=testing、DB_HOST=wedding-demo-db、DB_NAME=wedding_demo、執行者 www-data，任一不符即結束、不寫資料。
// - 只使用本次建立的臨時帳號（t4a_<run id>_*，隨機密碼只在記憶體）；不讀、不改既有示範帳號、群組或其他資料表。
// - 只輸出固定項目名稱與通過／失敗；不輸出密碼、雜湊、Session ID、Cookie 或原始 HTTP 內容。
// - 結束時（含失敗）逐筆以 id＋帳號刪除本次建立的帳號，並以雜湊快照確認原有 users／groups 未被改動。
//   外部強制終止（docker kill 等）時無法保證清理；依開頭印出的 run id 可列出精確殘留清單。
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const APP_DIR = '/var/www/html/wedding';
const BASE    = 'http://127.0.0.1:8080';   // 固定容器內 loopback
const PREFIX  = '/wedding/';
const LOGIN   = '/wedding/login.php';

ini_set('session.use_cookies', '0');        // CLI 不送 Cookie 標頭；不改儲存位置與格式
ini_set('session.cache_limiter', '');

$PASS = 0; $FAIL = 0; $SKIP = 0;
function report(string $name, bool $ok): void {
    global $PASS, $FAIL;
    if ($ok) $PASS++; else $FAIL++;
    echo ($ok ? '通過' : '失敗') . "  {$name}\n";
}
function skip(string $name, string $why): void {
    global $SKIP; $SKIP++;
    echo "未涵蓋  {$name}（{$why}）\n";
}
function stop(string $msg): never {
    fwrite(STDERR, "中止：{$msg}\n");
    exit(2);
}

// ── 1. 環境硬性確認（寫入任何資料之前）──
if (!function_exists('posix_geteuid')) stop('缺少 posix 擴充，無法確認執行者');
$who = posix_getpwuid(posix_geteuid())['name'] ?? '';
if ($who !== 'www-data') stop('必須以 www-data 執行（docker exec -u www-data）');
if (!is_file(APP_DIR . '/includes/db.php')) stop('找不到網站程式目錄');
require APP_DIR . '/includes/db.php';
if (APP_ENV !== 'testing')                    stop('APP_ENV 不是 testing');
if (env_raw('DB_HOST') !== 'wedding-demo-db') stop('DB_HOST 不是本機示範庫');
if (env_raw('DB_NAME') !== 'wedding_demo')    stop('DB_NAME 不是本機示範庫');
if (ini_get('session.save_handler') !== 'files' || ini_get('session.save_path') !== '/tmp'
    || ini_get('session.serialize_handler') !== 'php' || session_name() !== 'PHPSESSID') {
    stop('CLI 的 Session 設定與網站預期不同');
}

$db = getDB();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// ── HTTP 工具：不跟隨轉址；只回傳狀態碼、Location、Set-Cookie 與內文給程式判斷，不輸出 ──
final class Client {
    public ?string $sid = null;
    public static array $all = [];
    public function __construct() { self::$all[] = $this; }

    public function req(string $method, string $path, ?array $form = null, ?array $json = null, array $headers = []): array {
        if (!str_starts_with($path, PREFIX)) throw new RuntimeException('非預期路徑');
        $h = $headers;
        if ($this->sid !== null) $h[] = 'Cookie: PHPSESSID=' . $this->sid;
        $body = null;
        if ($form !== null) { $body = http_build_query($form); $h[] = 'Content-Type: application/x-www-form-urlencoded'; }
        if ($json !== null) { $body = json_encode($json);      $h[] = 'Content-Type: application/json'; }
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $h), 'content' => $body ?? '',
            'follow_location' => 0, 'max_redirects' => 0, 'ignore_errors' => true, 'timeout' => 15,
        ]]);
        $text = @file_get_contents(BASE . $path, false, $ctx);
        $hdr = $http_response_header ?? [];
        $status = 0; $loc = null;
        foreach ($hdr as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) $status = (int)$m[1];
            elseif (stripos($line, 'Location:') === 0) $loc = trim(substr($line, 9));
            elseif (preg_match('/^Set-Cookie:\s*PHPSESSID=([^;]*)(.*)$/i', $line, $m)) {
                $expired = $m[1] === '' || $m[1] === 'deleted' || preg_match('/expires=[^;]*19[0-9]{2}|max-age=0/i', $m[2]);
                $this->sid = $expired ? null : $m[1];
            }
        }
        return ['status' => $status, 'loc' => $loc, 'body' => (string)$text];
    }

    public function json(array $r): ?array {
        $d = json_decode($r['body'], true);
        return is_array($d) ? $d : null;
    }

    // 登入：回傳是否成功（302 → 第一個有權限的功能頁）
    // T1（2026-11-02）：G14 起登入後依組別權限進入功能頁，不一定是 guests.php；A1 另行嚴格檢查 guests.php。
    public function login(string $acc, string $pw): bool {
        $g = $this->req('GET', LOGIN);
        if (!preg_match('/name="csrf" value="([0-9a-f]{64})"/', $g['body'], $m)) return false;
        $r = $this->req('POST', LOGIN, ['account' => $acc, 'password' => $pw, 'csrf' => $m[1]]);
        $homes = ['guests', 'rsvp', 'seats', 'checkin', 'gift', 'cakes', 'budget', 'wedding', 'account'];
        return $r['status'] === 302 && in_array($r['loc'], array_map(fn($h) => "/wedding/pages/$h.php", $homes), true);
    }

    public function csrf(): ?string {
        $r = $this->req('GET', '/wedding/password.php');
        return preg_match('/const CSRF = "([0-9a-f]+)";/', $r['body'], $m) ? $m[1] : null;
    }

    // 登入狀態探針：GET change_password.php，有效 → 405，失效 → 401＋固定 JSON
    public function apiValid(): bool { return $this->req('GET', '/wedding/api/change_password.php')['status'] === 405; }
    public function apiRejected(): bool {
        $r = $this->req('GET', '/wedding/api/change_password.php');
        $d = $this->json($r);
        return $r['status'] === 401 && $d !== null && $d['ok'] === false && $d['error'] === '登入已失效，請重新登入';
    }
    public function pageRejected(): bool {
        $r = $this->req('GET', '/wedding/pages/guests.php');
        return $r['status'] === 302 && $r['loc'] === LOGIN;
    }

    public function changePw(string $cur, string $new, ?string $new2 = null, bool $withCsrf = true): array {
        $h = [];
        if ($withCsrf) { $t = $this->csrf(); if ($t === null) return ['status' => 0, 'loc' => null, 'body' => '']; $h[] = 'X-CSRF-Token: ' . $t; }
        return $this->req('POST', '/wedding/api/change_password.php',
            ['current_password' => $cur, 'new_password' => $new, 'new_password2' => $new2 ?? $new], null, $h);
    }

    public function accounts(array $payload): array {
        $t = $this->csrf();
        if ($t === null) return ['status' => 0, 'loc' => null, 'body' => ''];
        return $this->req('POST', '/wedding/api/accounts.php', null, $payload, ['X-CSRF-Token: ' . $t]);
    }
}

function wedding_is_ph(?string $e): bool { return str_ends_with(strtolower(trim((string)$e)), '@wedding.local'); }
function rnd_pw(): string { return 'T4a-' . bin2hex(random_bytes(12)); }
function hash_of(PDO $db, int $id): ?string {
    $s = $db->prepare('SELECT password FROM users WHERE id = ?'); $s->execute([$id]);
    $v = $s->fetchColumn(); return $v === false ? null : $v;
}
function snapshot(PDO $db, array $exclude): string {
    $u = array_values(array_filter($db->query('SELECT * FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        fn ($r) => !in_array((int)$r['id'], $exclude, true)));
    $g = $db->query('SELECT * FROM `groups` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    return hash('sha256', json_encode([$u, $g]));
}

// ── 2. 臨時帳號 ──
$run = bin2hex(random_bytes(4));
echo "run id：{$run}\n";
$roles = ['admin', 'user', 'user2', 'user3', 'lock', 'pending', 'ph', 'fs1', 'fs2', 'fs3', 'fs4', 'fs5'];
$PH = ['ph', 'fs1', 'fs2', 'fs3', 'fs4', 'fs5'];   // 佔位信箱帳號（模擬管理者建立、尚未首次設定）
$acc = []; foreach ($roles as $r) $acc[$r] = "t4a_{$run}_{$r}";
$mail = fn ($r) => in_array($r, $PH, true) ? "t4a_{$run}_{$r}@wedding.local" : "t4a_{$run}_{$r}@example.invalid";

$in = implode(',', array_fill(0, count($roles), '?'));
$c = $db->prepare("SELECT COUNT(*) FROM users WHERE account IN ($in) OR email IN ($in)");
$c->execute(array_merge(array_values($acc), array_map($mail, $roles)));
if ((int)$c->fetchColumn() > 0) stop('預定的測試帳號名稱已存在，未做任何變更');

$locked = $db->query('SELECT id FROM `groups` WHERE is_locked = 1 ORDER BY id LIMIT 1')->fetchColumn();
$normal = $db->query('SELECT id FROM `groups` WHERE is_locked = 0 ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
if ($locked === false || count($normal) < 2) stop('示範庫群組不足（需 1 個最高權限、2 個一般群組）');
[$gA, $gB] = array_map('intval', $normal);
$locked = (int)$locked;

$before  = snapshot($db, []);
$countB  = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
$created = [];   // id => account
$pw = [];
$sessFiles = [];

$cleanup = function () use ($db, &$created, &$sessFiles, $before, $countB, $run): void {
    static $done = false; if ($done) return; $done = true;
    foreach (Client::$all as $cl) { if ($cl->sid !== null) { try { $cl->req('GET', '/wedding/logout.php'); } catch (Throwable) {} } }
    foreach ($sessFiles as $f) { if (is_file($f)) @unlink($f); }
    $left = [];
    foreach ($created as $id => $a) {
        try { $db->prepare('DELETE FROM users WHERE id = ? AND account = ?')->execute([$id, $a]); }
        catch (Throwable) { $left[] = $a; }
    }
    $ok = $left === [] && snapshot($db, []) === $before && (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === $countB;
    report('清理：臨時帳號已刪除，原有 users／groups 未被改動', $ok);
    if (!$ok) echo "殘留檢查：run id {$run}；請以帳號名稱 t4a_{$run}_* 精確核對" . ($left ? '：' . implode('、', $left) : '') . "\n";
};
register_shutdown_function(function () use ($cleanup) {
    $cleanup();
    global $PASS, $FAIL, $SKIP;
    echo "----\n通過 {$PASS} 項，失敗 {$FAIL} 項，未涵蓋 {$SKIP} 項\n";
});

try {
    $ins = $db->prepare('INSERT INTO users (account, password, name, title, group_id, email, role, status) VALUES (?,?,?,?,?,?,?,?)');
    foreach ($roles as $r) {
        $pw[$r] = rnd_pw();
        $gid = match ($r) { 'admin' => $locked, 'pending' => null, default => $gA };
        $ins->execute([$acc[$r], password_hash($pw[$r], PASSWORD_DEFAULT), "T4A測試{$r}", '測試', $gid, $mail($r),
            $r === 'admin' ? 'admin' : 'staff', $r === 'pending' ? 'pending' : 'active']);
        $created[(int)$db->lastInsertId()] = $acc[$r];
    }
    $id = array_flip($created);   // account => id
    $uid = fn ($r) => (int)$id[$acc[$r]];

    // A1 登入、Session ID 更換
    $a = new Client();
    $g = $a->req('GET', LOGIN);
    $preSid = $a->sid;
    $okLogin = preg_match('/name="csrf" value="([0-9a-f]{64})"/', $g['body'], $m)
        && ($r = $a->req('POST', LOGIN, ['account' => $acc['admin'], 'password' => $pw['admin'], 'csrf' => $m[1]]))
        && $r['status'] === 302 && $r['loc'] === '/wedding/pages/guests.php';
    report('A1 正常登入導向 guests.php', (bool)$okLogin);
    report('A1 登入前後 Session ID 不同', $preSid !== null && $a->sid !== null && $preSid !== $a->sid);
    report('A1 登入後可開受保護頁', $a->req('GET', '/wedding/pages/guests.php')['status'] === 200);

    // A2 CSRF
    $x = new Client(); $x->req('GET', LOGIN);
    $r1 = $x->req('POST', LOGIN, ['account' => $acc['user'], 'password' => $pw['user']]);
    $r2 = $x->req('POST', LOGIN, ['account' => $acc['user'], 'password' => $pw['user'], 'csrf' => str_repeat('0', 64)]);
    report('A2 缺少／錯誤 CSRF 被拒且未登入',
        $r1['status'] === 200 && str_contains($r1['body'], '頁面已過期') &&
        $r2['status'] === 200 && str_contains($r2['body'], '頁面已過期') && $x->apiRejected());

    // A3 錯密碼與不存在帳號同訊息
    $f = function (string $ac, string $p): string {
        $c = new Client(); $g = $c->req('GET', LOGIN);
        preg_match('/name="csrf" value="([0-9a-f]{64})"/', $g['body'], $m);
        $r = $c->req('POST', LOGIN, ['account' => $ac, 'password' => $p, 'csrf' => $m[1] ?? '']);
        return ($r['status'] === 200 && str_contains($r['body'], '帳號或密碼錯誤')) ? 'same' : 'diff';
    };
    report('A3 錯誤密碼與不存在帳號回同一訊息', $f($acc['user'], 'wrong-' . rnd_pw()) === 'same' && $f("t4a_{$run}_nobody", rnd_pw()) === 'same');

    // A4 pending
    $p = new Client(); $g = $p->req('GET', LOGIN);
    preg_match('/name="csrf" value="([0-9a-f]{64})"/', $g['body'], $m);
    $r = $p->req('POST', LOGIN, ['account' => $acc['pending'], 'password' => $pw['pending'], 'csrf' => $m[1] ?? '']);
    report('A4 pending 帳號顯示審核中且未登入', $r['status'] === 200 && str_contains($r['body'], '審核中') && $p->apiRejected());

    // A5 本人改密碼：目前 Session 保留、其他 Session 失效
    $s1 = new Client(); $s2p = new Client(); $s2a = new Client();
    $okL = $s1->login($acc['user'], $pw['user']) && $s2p->login($acc['user'], $pw['user']) && $s2a->login($acc['user'], $pw['user']);
    $sidBefore = $s1->sid;
    $new = rnd_pw();
    $r = $s1->changePw($pw['user'], $new);
    $d = $s1->json($r);
    $okChg = $r['status'] === 200 && $d && $d['ok'] === true && ($d['data']['message'] ?? '') === '密碼已更新，其他裝置已登出';
    if ($okChg) $pw['user'] = $new;
    report('A5 本人改密碼成功', $okL && $okChg);
    report('A5 目前 Session 保留登入且已換 Session ID', $s1->apiValid() && $s1->sid !== null && $s1->sid !== $sidBefore);
    report('A5 其他 Session：頁面導回登入', $s2p->pageRejected());
    report('A5 其他 Session：API 回 401', $s2a->apiRejected());
    report('A5 新密碼可登入', (new Client())->login($acc['user'], $pw['user']));

    // A6 管理者改他人組別
    $u1 = new Client(); $u2 = new Client();
    $u1->login($acc['user'], $pw['user']); $u2->login($acc['user'], $pw['user']);
    $r = $a->accounts(['action' => 'update', 'id' => $uid('user'), 'name' => 'T4A測試user', 'title' => '測試', 'group_id' => $gB, 'password' => '']);
    report('A6 管理者改組別成功', ($a->json($r)['ok'] ?? false) === true);
    report('A6 被改組別者：頁面導回登入、API 回 401', $u1->pageRejected() && $u2->apiRejected());

    // A7 管理者重設他人密碼
    $u3 = new Client(); $u3->login($acc['user'], $pw['user']);
    $reset = rnd_pw();
    $r = $a->accounts(['action' => 'update', 'id' => $uid('user'), 'name' => 'T4A測試user', 'title' => '測試', 'group_id' => $gB, 'password' => $reset]);
    $ok7 = ($a->json($r)['ok'] ?? false) === true;
    $old = $pw['user']; if ($ok7) $pw['user'] = $reset;
    report('A7 管理者重設他人密碼：對方 Session 失效', $ok7 && $u3->apiRejected());
    report('A7 新密碼可登入、舊密碼不行', (new Client())->login($acc['user'], $pw['user']) && !(new Client())->login($acc['user'], $old));

    // A8 管理者改自己的密碼：自己保留、其他 Session 失效
    $b2 = new Client(); $b2->login($acc['admin'], $pw['admin']);
    $self = rnd_pw();
    $r = $a->accounts(['action' => 'update', 'id' => $uid('admin'), 'name' => 'T4A測試admin', 'title' => '測試', 'group_id' => $locked, 'password' => $self]);
    $d = $a->json($r);
    $ok8 = $d && $d['ok'] === true && empty($d['data']['relogin']);
    if ($ok8) $pw['admin'] = $self;
    report('A8 管理者改自己密碼：目前登入保留', $ok8 && $a->apiValid());
    report('A8 管理者改自己密碼：其他 Session 失效', $b2->apiRejected());

    // A9 改姓名不登出、姓名即時更新
    $u4 = new Client(); $u4->login($acc['user'], $pw['user']);
    $newName = 'T4A改名' . substr($run, 0, 4);
    $r = $a->accounts(['action' => 'update', 'id' => $uid('user'), 'name' => $newName, 'title' => '測試', 'group_id' => $gB, 'password' => '']);
    report('A9 改姓名後仍登入且姓名即時更新', ($a->json($r)['ok'] ?? false) === true && $u4->apiValid()
        && str_contains($u4->req('GET', '/wedding/password.php')['body'], $newName));

    // A10a 直接刪 DB 列 → Session 失效
    $u5 = new Client(); $u5->login($acc['user2'], $pw['user2']);
    $db->prepare('DELETE FROM users WHERE id = ? AND account = ?')->execute([$uid('user2'), $acc['user2']]);
    unset($created[$uid('user2')]);
    report('A10a 帳號列被刪除後 Session 失效（直接刪 DB）', $u5->apiRejected());

    // A10b 透過帳號管理刪除 API
    $u6 = new Client(); $u6->login($acc['user3'], $pw['user3']);
    $r = $a->accounts(['action' => 'delete', 'id' => $uid('user3')]);
    $gone = hash_of($db, $uid('user3')) === null;
    if ($gone) unset($created[$uid('user3')]);
    report('A10b 帳號管理刪除 API：帳號刪除且 Session 失效', ($a->json($r)['ok'] ?? false) === true && $gone && $u6->apiRejected());

    // A11 登出
    $u7 = new Client(); $u7->login($acc['user'], $pw['user']);
    $kept = $u7->sid;
    $r = $u7->req('GET', '/wedding/logout.php');
    $ok11 = $r['status'] === 302 && $u7->sid === null;
    $u7->sid = $kept; // 以登出前的 Cookie 再試
    report('A11 登出後 Cookie 清除；舊 Cookie：頁面導回登入', $ok11 && $u7->pageRejected());
    $u7->sid = $kept;
    report('A11 登出後舊 Cookie：API 回 401', $u7->apiRejected());

    // A12 忘記密碼（帳號＋信箱，原本流程）＋防偽檢查＋佔位信箱視為不符
    $mis = '帳號或信箱不正確，請確認後再試一次';
    $pub = function (Client $c, array $f): array {
        $g = $c->req('GET', '/wedding/edit.php');
        $t = preg_match('/var CSRF = "([0-9a-f]+)";/', $g['body'], $m) ? $m[1] : '';
        $r = $c->req('POST', '/wedding/api/chk_acc.php', $f + ['csrf' => $t]);
        return $c->json($r) ?? [];
    };
    $old = new Client(); $old->login($acc['user'], $pw['user']);
    $z = new Client();
    $h0 = hash_of($db, $uid('user'));
    $nc = $z->req('POST', '/wedding/api/chk_acc.php', ['action' => 'verify', 'account' => $acc['user'], 'email' => $mail('user')]);
    report('A12 忘記密碼：缺防偽檢查被拒', ($z->json($nc)['error'] ?? '') === '頁面已過期，請重新整理後再試');
    $bad = $pub($z, ['action' => 'verify', 'account' => $acc['user'], 'email' => "x{$run}@example.invalid"]);
    report('A12 忘記密碼：信箱錯誤回原本訊息', ($bad['ok'] ?? null) === false && ($bad['error'] ?? '') === $mis);
    $v = $pub($z, ['action' => 'verify', 'account' => $acc['user'], 'email' => strtoupper($mail('user'))]);
    $np = rnd_pw();
    $w = $pub($z, ['action' => 'reset', 'account' => $acc['user'], 'email' => $mail('user'), 'new_password' => $np]);
    $ok12 = ($v['ok'] ?? false) === true && ($w['ok'] ?? false) === true && hash_of($db, $uid('user')) !== $h0;
    if ($ok12) $pw['user'] = $np;
    report('A12 忘記密碼：帳號＋信箱驗證與重設成功', $ok12);
    report('A12 重設後舊登入失效、新密碼可登入', $old->apiRejected() && (new Client())->login($acc['user'], $pw['user']));
    $hp = hash_of($db, $uid('ph'));
    $pv = $pub($z, ['action' => 'verify', 'account' => $acc['ph'], 'email' => $mail('ph')]);
    $pr = $pub($z, ['action' => 'reset', 'account' => $acc['ph'], 'email' => $mail('ph'), 'new_password' => rnd_pw()]);
    report('A12 佔位信箱帳號：verify／reset 皆回原本訊息且密碼未變',
        ($pv['error'] ?? '') === $mis && ($pr['error'] ?? '') === $mis && hash_of($db, $uid('ph')) === $hp);
    $h0 = hash_of($db, $uid('user'));

    // F 首次登入設定（管理者建立的佔位信箱帳號）
    $fsPost = function (Client $c, array $f, bool $csrf = true): array {
        $h = [];
        if ($csrf) {
            $g = $c->req('GET', '/wedding/first_setup.php');
            if (!preg_match('/const CSRF = "([0-9a-f]+)";/', $g['body'], $m)) return ['status' => 0, 'loc' => null, 'body' => ''];
            $h[] = 'X-CSRF-Token: ' . $m[1];
        }
        return $c->req('POST', '/wedding/api/first_setup.php', $f, null, $h);
    };
    $emailOf = function (int $uid) use ($db): ?string { $s = $db->prepare('SELECT email FROM users WHERE id = ?'); $s->execute([$uid]); $v = $s->fetchColumn(); return $v === false ? null : $v; };
    $f1 = new Client(); $g = $f1->req('GET', LOGIN);
    preg_match('/name="csrf" value="([0-9a-f]{64})"/', $g['body'], $m);
    $r = $f1->req('POST', LOGIN, ['account' => $acc['fs1'], 'password' => $pw['fs1'], 'csrf' => $m[1] ?? '']);
    report('F1 佔位帳號登入後導向首次設定頁', $r['status'] === 302 && $r['loc'] === '/wedding/first_setup.php');
    $p = $f1->req('GET', '/wedding/pages/guests.php');
    $a = $f1->req('GET', '/wedding/api/change_password.php');
    report('F2 未完成設定：其他頁導向設定頁、API 回 403', $p['status'] === 302 && $p['loc'] === '/wedding/first_setup.php'
        && $a['status'] === 403 && ($f1->json($a)['error'] ?? '') === '請先完成首次登入設定');
    report('F3 首次設定頁可開啟', $f1->req('GET', '/wedding/first_setup.php')['status'] === 200);
    $chk = fn (string $e) => ($f1->json($fsPost($f1, ['action' => 'check_email', 'email' => $e]))['data']['status'] ?? '');
    report('F4 即時比對：格式錯／佔位／重複（不分大小寫）／可用',
        $chk('abc') === 'invalid' && $chk("x{$run}@WEDDING.local") === 'placeholder'
        && $chk(strtoupper($mail('admin'))) === 'duplicate' && $chk("fs1_{$run}@example.invalid") === 'ok');
    $f1b = new Client(); $f1b->login($acc['fs1'], $pw['fs1']);   // 另一裝置（login 判定導向 guests 失敗，改以 API 403 確認已登入）
    $e1 = $emailOf($uid('fs1')); $h1 = hash_of($db, $uid('fs1'));
    $x1 = $fsPost($f1, ['action' => 'submit', 'email' => "fs1_{$run}@example.invalid", 'new_password' => rnd_pw(), 'new_password2' => rnd_pw()], false);
    $x2 = $fsPost($f1, ['action' => 'submit', 'email' => "fs1_{$run}@example.invalid", 'new_password' => 'short1', 'new_password2' => 'short1']);
    $x3 = $fsPost($f1, ['action' => 'submit', 'email' => "fs1_{$run}@example.invalid", 'new_password' => $pw['fs1'], 'new_password2' => $pw['fs1']]);
    $x4 = $fsPost($f1, ['action' => 'submit', 'email' => $mail('admin'), 'new_password' => 'N' . rnd_pw(), 'new_password2' => '']);
    $np = rnd_pw();
    $x5 = $fsPost($f1, ['action' => 'submit', 'email' => $mail('admin'), 'new_password' => $np, 'new_password2' => $np]);
    $x6 = $fsPost($f1, ['action' => 'submit', 'email' => "x{$run}@wedding.local", 'new_password' => $np, 'new_password2' => $np]);
    report('F5 送出錯誤：缺 CSRF／密碼太短／與目前相同／兩次不同／信箱重複／佔位，皆未寫入',
        $x1['status'] === 403 && ($f1->json($x2)['error'] ?? '') === '新密碼至少需要 8 個字元'
        && ($f1->json($x3)['error'] ?? '') === '新密碼不可與目前密碼相同'
        && ($f1->json($x4)['error'] ?? '') === '兩次輸入的新密碼不一致'
        && ($f1->json($x5)['error'] ?? '') === '此信箱已有人使用，請更換其他信箱'
        && ($f1->json($x6)['error'] ?? '') === '請輸入您的個人信箱'
        && $emailOf($uid('fs1')) === $e1 && hash_of($db, $uid('fs1')) === $h1);
    $newMail = "FS1_{$run}@Example.invalid";
    $np = rnd_pw();
    $ok = $f1->json($fsPost($f1, ['action' => 'submit', 'email' => $newMail, 'new_password' => $np, 'new_password2' => $np]));
    $okF = ($ok['ok'] ?? false) === true && empty($ok['data']['relogin']);
    if ($okF) $pw['fs1'] = $np;
    report('F6 設定成功：信箱（轉小寫）與密碼已更新', $okF && $emailOf($uid('fs1')) === strtolower($newMail) && hash_of($db, $uid('fs1')) !== $h1);
    $p2 = $f1->req('GET', '/wedding/first_setup.php');
    report('F7 設定後可正常使用，再開設定頁導向賓客管理',
        $f1->req('GET', '/wedding/pages/guests.php')['status'] === 200 && $p2['status'] === 302 && $p2['loc'] === '/wedding/pages/guests.php');
    report('F8 設定後另一裝置的登入失效', $f1b->apiRejected());
    $f2 = new Client(); $f2->login($acc['fs2'], $pw['fs2']);
    $f3 = new Client(); $f3->login($acc['fs3'], $pw['fs3']);
    $shared = "shared_{$run}@example.invalid";
    $ck = $f2->json($fsPost($f2, ['action' => 'check_email', 'email' => $shared]))['data']['status'] ?? '';
    $np3 = rnd_pw(); $np2 = rnd_pw();
    $s3 = $f3->json($fsPost($f3, ['action' => 'submit', 'email' => $shared, 'new_password' => $np3, 'new_password2' => $np3]));
    $s2 = $f2->json($fsPost($f2, ['action' => 'submit', 'email' => $shared, 'new_password' => $np2, 'new_password2' => $np2]));
    report('F9 即時比對通過後被他人搶先使用，送出時仍被擋', $ck === 'ok' && ($s3['ok'] ?? false) === true
        && ($s2['error'] ?? '') === '此信箱已有人使用，請更換其他信箱' && wedding_is_ph($emailOf($uid('fs2'))));
    // F10 兩人同時以同一信箱送出（curl_multi 並行）
    $f4 = new Client(); $f4->login($acc['fs4'], $pw['fs4']);
    $f5 = new Client(); $f5->login($acc['fs5'], $pw['fs5']);
    $race = "race_{$run}@example.invalid";
    $mk = function (Client $c) use ($race) {
        $g = $c->req('GET', '/wedding/first_setup.php');
        preg_match('/const CSRF = "([0-9a-f]+)";/', $g['body'], $m);
        $p = rnd_pw();
        $h = curl_init(BASE . '/wedding/api/first_setup.php');
        curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Cookie: PHPSESSID=' . $c->sid, 'X-CSRF-Token: ' . ($m[1] ?? '')],
            CURLOPT_POSTFIELDS => http_build_query(['action' => 'submit', 'email' => $race, 'new_password' => $p, 'new_password2' => $p])]);
        return $h;
    };
    if (!function_exists('curl_multi_init')) {
        skip('F10 同信箱並行送出', '容器缺 curl 擴充');
    } else {
        $ha = $mk($f4); $hb = $mk($f5);
        $mh = curl_multi_init(); curl_multi_add_handle($mh, $ha); curl_multi_add_handle($mh, $hb);
        do { curl_multi_exec($mh, $run_); curl_multi_select($mh); } while ($run_ > 0);
        $ra = json_decode(curl_multi_getcontent($ha), true) ?? []; $rb = json_decode(curl_multi_getcontent($hb), true) ?? [];
        curl_multi_remove_handle($mh, $ha); curl_multi_remove_handle($mh, $hb); curl_multi_close($mh);
        $wins = (int)(($ra['ok'] ?? false) === true) + (int)(($rb['ok'] ?? false) === true);
        $s = $db->prepare('SELECT COUNT(*) FROM users WHERE LOWER(email) = ?'); $s->execute([$race]);
        report('F10 同信箱並行送出：只有一個成功、資料庫僅一筆', $wins === 1 && (int)$s->fetchColumn() === 1);
    }

    // A13 修改密碼頁與 API 的錯誤情況
    $anon = new Client();
    $e = $anon->req('GET', '/wedding/password.php');
    report('A13 未登入開 password.php 導回登入', $e['status'] === 302 && $e['loc'] === LOGIN);
    $u8 = new Client(); $u8->login($acc['user'], $pw['user']);
    $cases = [
        '目前密碼錯'   => [$u8->changePw('wrong-' . rnd_pw(), rnd_pw()), 400, '目前密碼不正確'],
        '缺 CSRF'     => [$u8->changePw($pw['user'], rnd_pw(), null, false), 403, 'CSRF 驗證失敗'],
        '兩次不同'     => [$u8->changePw($pw['user'], rnd_pw(), rnd_pw()), 400, '兩次輸入的新密碼不一致'],
        '太短'        => [$u8->changePw($pw['user'], 'short1'), 400, '新密碼至少需要 8 個字元'],
        '與目前相同'   => [$u8->changePw($pw['user'], $pw['user']), 400, '新密碼不可與目前密碼相同'],
    ];
    foreach ($cases as $n => [$r, $st, $msg]) {
        report("A13 改密碼錯誤：{$n}", $r['status'] === $st && ($u8->json($r)['error'] ?? '') === $msg);
    }
    report('A13 以上錯誤情況密碼皆未變', hash_of($db, $uid('user')) === $h0);

    // A17 無指紋的舊式 Session（以 www-data 建立，網站可讀）
    $mk = function () use ($uid, &$sessFiles): ?string {
        session_start();
        $sid = session_id();
        $_SESSION = ['user_id' => $uid('user'), 'user_name' => 'x', 'group_id' => 0, 'user_role' => 'staff'];
        session_write_close();
        $sessFiles[] = "/tmp/sess_{$sid}";
        session_id($sid); session_start();
        $ok = (int)($_SESSION['user_id'] ?? 0) === $uid('user') && !isset($_SESSION['account_fp']);
        session_write_close();
        session_id('');
        return $ok && is_file("/tmp/sess_{$sid}") ? $sid : null;
    };
    $sA = $mk(); $sB = $mk();
    report('A17 測試 Session 建立成功（有 user_id、無 account_fp）', $sA !== null && $sB !== null);
    if ($sA !== null && $sB !== null) {
        $q1 = new Client(); $q1->sid = $sA;
        $q2 = new Client(); $q2->sid = $sB;
        report('A17 無指紋 Session：頁面導回登入、API 回 401', $q1->pageRejected() && $q2->apiRejected());
        clearstatcache();
        report('A17 無指紋 Session 檔已被網站清除', !is_file("/tmp/sess_{$sA}") && !is_file("/tmp/sess_{$sB}"));
    }

    // A18 鎖定後再驗（只改 _lock 帳號）
    require APP_DIR . '/includes/auth.php';
    $lid = $uid('lock');
    $row = function () use ($db, $lid) { $s = $db->prepare('SELECT id, name, password, group_id, role, status FROM users WHERE id = ?'); $s->execute([$lid]); return $s->fetch(); };
    $_SESSION = ['user_id' => $lid, 'account_fp' => wedding_fingerprint($row())];
    $h1 = hash_of($db, $lid);
    $try = function () use ($db) { $db->beginTransaction(); $r = wedding_lock_current_user($db); $db->rollBack(); return $r; };
    report('A18 對照組：未變更時鎖定驗證通過', $try() !== null);
    $db->prepare('UPDATE users SET group_id = ? WHERE id = ?')->execute([$gB, $lid]);
    report('A18 組別被改後鎖定驗證回 null', $try() === null);
    $db->prepare('UPDATE users SET group_id = ?, status = ? WHERE id = ?')->execute([$gA, 'pending', $lid]);
    report('A18 狀態改 pending 後鎖定驗證回 null', $try() === null);
    report('A18 密碼雜湊未變', hash_of($db, $lid) === $h1);
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) { $sessFiles[] = '/tmp/sess_' . session_id(); session_destroy(); }
} catch (Throwable $e) {
    report('執行過程未發生例外（' . get_class($e) . '）', false);
}

$cleanup();
exit($FAIL === 0 ? 0 : 1);
