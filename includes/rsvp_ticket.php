<?php
// 公開 RSVP 的伺服器端檢查（第 4b 批，2026-10-18）。畫面與流程不變。
// 1. 比對憑證：api/rsvp_match.php 回傳同名名單時附上伺服器簽章的憑證（婚禮、姓名、回傳的 id、2 小時期限），
//    rsvp_submit.php 只在憑證有效時才採用前端送來的 matched_guest_id，防止竄改 id 覆寫其他賓客。
//    簽章只防竄改，不是加密，也不證明填表者本人。
// 2. 來源檢查：拒絕由其他網站發起的請求（不依賴 Session，避免縮短 2 小時的填寫時間）。
require_once __DIR__ . '/db.php';

const RSVP_TICKET_TTL = 7200;          // 2 小時（使用者 2026-10-18 決定）
const RSVP_TICKET_MAX_LEN = 2048;
const RSVP_TICKET_MAX_IDS = 50;

function rsvp_b64e(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function rsvp_b64d(string $s): string|false {
    if ($s === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $s)) return false;
    return base64_decode(strtr($s, '-_', '+/'), true);
}

// 由既有伺服器祕密值以固定用途標籤衍生的專用金鑰（不與登入指紋共用輸入格式）
function rsvp_ticket_key(): string {
    return hash_hmac('sha256', 'wedding-rsvp-ticket-v1', session_fingerprint_key(), true);
}

function rsvp_ticket_issue(int $wid, string $name, array $ids, ?int $now = null): string {
    $now ??= time();
    $payload = json_encode([
        'v' => 1, 'w' => $wid, 'n' => trim($name),
        'ids' => array_values(array_map('intval', $ids)),
        'iat' => $now, 'exp' => $now + RSVP_TICKET_TTL,
    ], JSON_UNESCAPED_UNICODE);
    $body = rsvp_b64e($payload);
    return $body . '.' . rsvp_b64e(hash_hmac('sha256', $body, rsvp_ticket_key(), true));
}

// 任何不符一律回 false；不輸出憑證內容
function rsvp_ticket_verify(string $ticket, int $wid, string $name, int $id, ?int $now = null): bool {
    $now ??= time();
    if ($ticket === '' || strlen($ticket) > RSVP_TICKET_MAX_LEN || $id <= 0) return false;
    $parts = explode('.', $ticket);
    if (count($parts) !== 2) return false;
    [$body, $sig] = $parts;
    $sigRaw = rsvp_b64d($sig);
    if ($sigRaw === false || !hash_equals(hash_hmac('sha256', $body, rsvp_ticket_key(), true), $sigRaw)) return false;
    $json = rsvp_b64d($body);
    if ($json === false) return false;
    $p = json_decode($json, true);
    if (!is_array($p)) return false;
    if (($p['v'] ?? null) !== 1 || ($p['w'] ?? null) !== $wid) return false;
    if (!is_string($p['n'] ?? null) || $p['n'] !== trim($name)) return false;
    if (!is_int($p['iat'] ?? null) || !is_int($p['exp'] ?? null)) return false;
    if ($p['iat'] > $now + 60 || $now > $p['exp']) return false;
    $ids = $p['ids'] ?? null;
    if (!is_array($ids) || count($ids) === 0 || count($ids) > RSVP_TICKET_MAX_IDS) return false;
    foreach ($ids as $x) { if (!is_int($x) || $x <= 0) return false; }
    return in_array($id, $ids, true);
}

// 來源檢查（E1／E2，2026-10-18）：Origin 必須與設定 APP_ORIGIN 完全相同（協定＋主機＋port）；
// 送出（POST）時完全沒有來源標頭 → 拒絕；查姓名（GET）時沒有 → 放行（舊 iPhone 相容）。不讀代理標頭。
function rsvp_same_origin(bool $isPost): bool {
    $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;
    if ($site !== null && !in_array($site, ['same-origin', 'none'], true)) return false;
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    if ($origin !== null) {
        $n = wedding_origin_normalize($origin);
        return $n !== null && $n === app_origin();
    }
    return $site !== null || !$isPost;
}

// 統一的「請重新整理」回應（前端收到 reload:true 會跳訊息並重新載入）
function rsvp_reload(string $msg): never {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'reload' => true, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

// RSVP 判斷順序（2026-10-19，使用者決定；查姓名與送出共用，送出端在交易＋婚禮資料列鎖內呼叫）
// 1. already  ：同婚禮＋同姓名＋同完整電話，且為已回覆（含不出席）或名單外新增 → 已填寫，停止
// 2. exact    ：同姓名＋同電話的預建待回覆賓客剛好 1 筆 → 直接對應這筆（不讓賓客另選、不新增）
//    dup_exact：同姓名＋同電話的預建待回覆賓客 2 筆以上（後台資料重複）→ 請聯繫新人，不寫入
// 3. name     ：以上皆無 → 原本的姓名比對（1 筆自動對應、多筆選擇、0 筆新增名單外）
const RSVP_ALREADY_MSG = '您已經填寫過了，如需修改請聯繫新人。';
const RSVP_DUP_MSG     = '您的資料需要新人協助確認，請聯繫新人。';
const RSVP_PHONE_MSG   = '請輸入正確的手機號碼（09開頭，共10碼數字）';

function rsvp_resolve(PDO $db, int $wid, string $name, string $phone): array {
    // 2026-10-21（N2）：匹配後姓名可能存在 rsvp_name（表單填寫的姓名），也算已填寫；其餘判斷順序不變
    $q = $db->prepare("SELECT id FROM guests WHERE wedding_id=? AND (name=? OR rsvp_name=?) AND phone=?
        AND (rsvp_status <> 'pending' OR not_in_list = 1) LIMIT 1");
    $q->execute([$wid, $name, $name, $phone]);
    if ($q->fetch()) return ['type' => 'already'];

    $q = $db->prepare("SELECT id FROM guests WHERE wedding_id=? AND name=? AND phone=?
        AND rsvp_status = 'pending' AND not_in_list = 0 ORDER BY id LIMIT 2");
    $q->execute([$wid, $name, $phone]);
    $ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    if (count($ids) === 1) return ['type' => 'exact', 'id' => $ids[0]];
    if (count($ids) > 1)   return ['type' => 'dup_exact'];
    return ['type' => 'name'];
}
