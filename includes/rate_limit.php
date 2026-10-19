<?php
// 猜測次數限制（第 4c 批，2026-10-18）。單一網站實例、容器內檔案儲存。
// 狀態（每個計數鍵）：start 時間窗起點、fails 已確認次數、pending 處理中的預留、until 暫停截止。
// 規則：
//   begin   ：暫停中 → 拒絕（不計入、不延長）；已確認次數＋預留數達門檻 → 拒絕；否則加入一筆預留。
//   finish  ：移除自己的預留；$count=true 才累加次數，達門檻時設定暫停：
//             失敗型（$pause>0）→ until=現在+暫停，並把次數歸零、新時間窗從暫停結束開始；
//             計次型（$pause=0）→ until=時間窗結束。
//   release ：未執行驗證就結束 → 只移除預留，不計入。請求結束時未完成的預留自動釋放；強制終止者 60 秒後逾時清除。
// 檔案：/tmp/wedding-ratelimit/，檔名為 HMAC 雜湊（不含帳號、姓名或 IP 原文）；
//       256 個分段鎖檔永不刪除，紀錄的讀寫、歸零、刪除都在對應分段鎖內進行。
// 讀寫失敗丟出 RateLimitUnavailable，由呼叫端回 503；不默默放行。
require_once __DIR__ . '/db.php';

final class RateLimitUnavailable extends RuntimeException {}

const RL_DIR         = '/tmp/wedding-ratelimit';
const RL_MAX_FILES   = 50000;
const RL_PENDING_TTL = 60;

// 現在時間：只有命令列測試可以指定
function rl_now(): int { return $GLOBALS['__rl_test_now'] ?? time(); }
function rl_test_set_now(?int $t): void {
    if (PHP_SAPI !== 'cli') throw new LogicException('only for cli tests');
    $GLOBALS['__rl_test_now'] = $t;
}

function rl_norm(string $s): string { return mb_strtolower(trim($s), 'UTF-8'); }

// 來源 IP：RATE_LIMIT_IP_SOURCE=disabled 時回 null（IP 類規則略過）
function rl_client_ip(): ?string {
    $src = rate_limit_ip_source();
    if ($src === 'disabled') return null;
    if ($src === 'cf_connecting_ip') {
        // 2026-10-19（使用者決定 Q1＝B、Q2＝C）：讀 Cloudflare 提供的 CF-Connecting-IP，只用於限速分組，不作身分或授權依據。
        // 不讀 X-Forwarded-For、不退回連線位址（Render 內部代理）。缺失或無效 → 固定來源鍵 unknown，並寫節流警示。
        $key = rl_ip_key((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($key === null) { rl_warn_source_missing(); return 'unknown'; }
        return $key;
    }
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return $ip === '' ? null : $ip;
}

// 單一 IP 字串 → 限速來源鍵：IPv4 原樣（標準寫法）；IPv4-mapped IPv6 → 對應 IPv4；IPv6 → 前 64 位元網段「xxxx::/64」。
// 不接受清單、空白或其他格式（回 null）。
function rl_ip_key(string $raw): ?string {
    $raw = trim($raw);
    if ($raw === '' || strlen($raw) > 64 || !filter_var($raw, FILTER_VALIDATE_IP)) return null;
    $bin = @inet_pton($raw);
    if ($bin === false) return null;
    if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") $bin = substr($bin, 12);
    if (strlen($bin) === 4) return inet_ntop($bin);
    return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
}

// 來源標頭缺失／無效的警示：不含 IP；同一容器 10 分鐘最多一次（時間戳檔的讀寫在同一檔案鎖內）。警示失敗不影響請求。
function rl_warn_source_missing(): void {
    try {
        $fp = @fopen(rl_dir() . '/warn_source_missing', 'c+');
        if (!$fp) return;
        if (flock($fp, LOCK_EX)) {
            $last = (int)stream_get_contents($fp);
            $now = rl_now();
            if ($now - $last >= 600) {
                ftruncate($fp, 0); rewind($fp); fwrite($fp, (string)$now); fflush($fp);
                error_log('[wedding] 限速來源標頭缺失或無效：IP 類限制改以 unknown 共用計數（10 分鐘內不再重複提示）');
            }
            flock($fp, LOCK_UN);
        }
        fclose($fp);
    } catch (Throwable) {}
}

function rl_dir(): string {
    if (!is_dir(RL_DIR) && !@mkdir(RL_DIR, 0700, true) && !is_dir(RL_DIR)) throw new RateLimitUnavailable('mkdir');
    if (!is_writable(RL_DIR)) throw new RateLimitUnavailable('not writable');
    return RL_DIR;
}

function rl_hash(string $scope, string $key): string {
    static $k = null;
    $k ??= hash_hmac('sha256', 'wedding-ratelimit-v1', session_fingerprint_key(), true);
    return hash_hmac('sha256', $scope . "\x1f" . $key, $k);
}

function rl_locked(string $h, callable $fn): mixed {
    $dir = rl_dir();
    $fp = @fopen($dir . '/lock-' . substr($h, 0, 2), 'c');
    if ($fp === false) throw new RateLimitUnavailable('lock open');
    if (!flock($fp, LOCK_EX)) { fclose($fp); throw new RateLimitUnavailable('lock'); }
    try {
        return $fn($dir . '/r-' . $h . '.json');
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function rl_load(string $f): array {
    $d = ['start' => 0, 'fails' => 0, 'pending' => [], 'until' => 0];
    if (!is_file($f)) return $d;
    $s = @file_get_contents($f);
    if ($s === false) throw new RateLimitUnavailable('read');
    $j = json_decode($s, true);
    return is_array($j) ? $j + $d : $d;
}

function rl_save(string $f, array $d): void {
    $tmp = $f . '.tmp';
    if (@file_put_contents($tmp, json_encode($d)) === false || !@rename($tmp, $f)) throw new RateLimitUnavailable('write');
}

// 偶爾清除過期紀錄；檔案數達上限時建立 full 標記，新鍵回 503，直到清理後低於上限
function rl_maintain(bool $force = false): void {
    if (!$force && random_int(1, 100) !== 1) return;
    $dir = rl_dir();
    $now = rl_now();
    $files = glob($dir . '/r-*.json') ?: [];
    $left = 0;
    foreach ($files as $f) {
        $h = substr(basename($f, '.json'), 2);
        rl_locked($h, function (string $file) use ($now, &$left) {
            if (!is_file($file)) return;
            $d = rl_load($file);
            $live = array_filter($d['pending'], fn ($p) => $p['exp'] > $now);
            // 時間窗與暫停都已結束、沒有預留 → 刪除（紀錄內的 window 由 begin 寫入）
            if ($d['until'] <= $now && !$live && $d['start'] + ($d['window'] ?? 0) <= $now) { @unlink($file); return; }
            $left++;
        });
    }
    $flag = $dir . '/full';
    if ($left >= RL_MAX_FILES) @touch($flag); elseif (is_file($flag)) @unlink($flag);
}

function rl_begin(string $scope, string $key, int $limit, int $window, int $pause): array {
    $h = rl_hash($scope, $key);
    $id = bin2hex(random_bytes(8));
    $r = rl_locked($h, function (string $f) use ($limit, $window, $id) {
        $now = rl_now();
        $isNew = !is_file($f);
        if ($isNew && is_file(RL_DIR . '/full')) throw new RateLimitUnavailable('full');
        $d = rl_load($f);
        if ($d['until'] > $now) return ['ok' => false, 'retry' => $d['until'] - $now];
        if ($d['start'] + $window <= $now) { $d['start'] = $now; $d['fails'] = 0; }
        $d['pending'] = array_values(array_filter($d['pending'], fn ($p) => $p['exp'] > $now));
        if ($d['fails'] + count($d['pending']) >= $limit) return ['ok' => false, 'retry' => 2];  // 同時處理中的請求已占滿名額
        $d['pending'][] = ['id' => $id, 'exp' => $now + RL_PENDING_TTL];
        $d['window'] = $window;
        rl_save($f, $d);
        return ['ok' => true];
    });
    rl_maintain();
    if (!$r['ok']) return $r;
    $tok = ['h' => $h, 'id' => $id, 'limit' => $limit, 'window' => $window, 'pause' => $pause];
    $GLOBALS['__rl_open'][$h . $id] = $tok;
    return ['ok' => true, 'tok' => $tok];
}

function rl_finish(array $tok, bool $count, bool $clear = false): void {
    unset($GLOBALS['__rl_open'][$tok['h'] . $tok['id']]);
    rl_locked($tok['h'], function (string $f) use ($tok, $count, $clear) {
        $now = rl_now();
        $d = rl_load($f);
        $d['pending'] = array_values(array_filter($d['pending'], fn ($p) => $p['id'] !== $tok['id'] && $p['exp'] > $now));
        if ($clear) {
            $d['fails'] = 0;
        } elseif ($count) {
            if ($d['start'] + $tok['window'] <= $now) { $d['start'] = $now; $d['fails'] = 0; }
            $d['fails']++;
            if ($d['fails'] >= $tok['limit']) {
                if ($tok['pause'] > 0) {
                    $d['until'] = $now + $tok['pause'];
                    $d['start'] = $d['until'];
                    $d['fails'] = 0;
                } else {
                    $d['until'] = $d['start'] + $tok['window'];
                }
            }
        }
        $d['window'] = $tok['window'];
        rl_save($f, $d);
    });
}

function rl_release(array $tok): void {
    unset($GLOBALS['__rl_open'][$tok['h'] . $tok['id']]);
    rl_locked($tok['h'], function (string $f) use ($tok) {
        if (!is_file($f)) return;
        $d = rl_load($f);
        $d['pending'] = array_values(array_filter($d['pending'], fn ($p) => $p['id'] !== $tok['id']));
        rl_save($f, $d);
    });
}

// 多條規則：依序開始；任一拒絕 → 已開始的全部釋放（不留下失敗或暫停）。$rules 內 key 為 null 者略過
function rl_begin_all(array $rules): array {
    $toks = [];
    foreach ($rules as [$scope, $key, $limit, $window, $pause]) {
        if ($key === null) continue;
        try {
            $r = rl_begin($scope, $key, $limit, $window, $pause);
        } catch (Throwable $e) {
            foreach ($toks as $t) { try { rl_release($t); } catch (Throwable) {} }
            throw $e;
        }
        if (!$r['ok']) {
            foreach ($toks as $t) rl_release($t);
            return ['ok' => false, 'retry' => $r['retry']];
        }
        $toks[$scope] = $r['tok'];
    }
    return ['ok' => true, 'toks' => $toks];
}

// 完成多條規則；$clearScopes 內的規則改為歸零（例如登入成功的「帳號＋IP」）
function rl_finish_all(array $toks, bool $count, array $clearScopes = []): void {
    foreach ($toks as $scope => $t) {
        try { rl_finish($t, $count, in_array($scope, $clearScopes, true)); }
        catch (Throwable $e) { wedding_log('RATE_LIMIT', $e); }
    }
}

// 每次請求都計入（L5、L7）
function rl_hit(string $scope, ?string $key, int $limit, int $window): array {
    if ($key === null) return ['ok' => true];
    $r = rl_begin($scope, $key, $limit, $window, 0);
    if (!$r['ok']) return $r;
    rl_finish($r['tok'], true);
    return ['ok' => true];
}

// 只供測試與「登入成功歸零」以外的必要清除：刪除單一鍵紀錄（在分段鎖內）
function rl_reset(string $scope, string $key): void {
    rl_locked(rl_hash($scope, $key), function (string $f) { if (is_file($f)) @unlink($f); });
}

function rl_minutes(int $sec): int { return max(1, (int)ceil($sec / 60)); }

// JSON 端點的回應
function rl_json_429(int $retry, string $msg): never {
    http_response_code(429);
    header('Retry-After: ' . max(1, $retry));
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $msg, 'data' => null], JSON_UNESCAPED_UNICODE);
    exit;
}
function rl_json_503(Throwable $e): never {
    wedding_log('RATE_LIMIT', $e);
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => '系統忙碌，請稍後再試', 'data' => null], JSON_UNESCAPED_UNICODE);
    exit;
}

// 請求結束時釋放尚未完成的預留（例外、提早結束、使用者中斷）
register_shutdown_function(function () {
    foreach ($GLOBALS['__rl_open'] ?? [] as $t) { try { rl_release($t); } catch (Throwable) {} }
});
