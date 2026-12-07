<?php
require_once __DIR__ . '/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ── 帳號指紋（第 4a 批）──
// 使用者 id、密碼雜湊、組別、角色、狀態任一改變，既有登入全部失效。
// 只存在伺服器 Session，不回傳前端、不寫日誌。
function wedding_fingerprint(array $u): string {
    $data = implode("\x1f", [
        (string)$u['id'], (string)$u['password'], (string)($u['group_id'] ?? ''),
        (string)$u['role'], (string)$u['status'],
    ]);
    return hash_hmac('sha256', $data, session_fingerprint_key());
}

// 登入成功時呼叫：先換 Session ID，成功才寫入使用者資料；失敗回 false 且不留任何登入資料
function wedding_login_session(array $u): bool {
    $fp = wedding_fingerprint($u);
    if (!session_regenerate_id(true)) {
        wedding_clear_session();
        return false;
    }
    $_SESSION = [
        'user_id'    => (int)$u['id'],
        'user_name'  => $u['name'],
        'user_role'  => $u['role'],
        'group_id'   => $u['group_id'],
        'wedding_id' => 1, // 沿用：預設第一場婚禮
        'csrf'       => bin2hex(random_bytes(32)),
        'account_fp' => $fp,
    ];
    return true;
}

// 修改密碼／帳號資料成功後保留目前登入：換 Session ID 並更新指紋。失敗回 false（呼叫端要求重新登入）
function wedding_refresh_login(array $u): bool {
    $fp = wedding_fingerprint($u);
    if (!session_regenerate_id(true)) {
        wedding_clear_session();
        return false;
    }
    $_SESSION['account_fp'] = $fp;
    $_SESSION['user_name']  = $u['name'];
    return true;
}

// 清空 Session 並讓 Cookie 以相同參數過期
function wedding_clear_session(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies') && !headers_sent()) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'domain'   => $p['domain'],
            'secure'   => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'] ?: 'Lax',
        ]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
}

function wedding_is_api_request(): bool {
    return str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/');
}

// 讓目前登入失效並結束請求：API 回 401 JSON，頁面導回登入
function wedding_reject_login(): void {
    wedding_clear_session();
    if (wedding_is_api_request()) jsonErr('登入已失效，請重新登入', 401);
    header('Location: /wedding/login.php');
    exit;
}

// 管理者建立帳號時自動產生的佔位信箱（帳號@wedding.local）：所有判斷共用此函式
function wedding_is_placeholder_email(?string $email): bool {
    return str_ends_with(strtolower(trim((string)$email)), '@wedding.local');
}

// 本次請求 requireLogin() 查到的帳號資料（含 email），供首次設定頁使用
function wedding_auth_row(?array $set = null): ?array {
    static $row = null;
    if ($set !== null) $row = $set;
    return $row;
}

// 登入驗證：每次請求以使用者 id 查一次 users，重算指紋比對。
// 查詢失敗不攔截：交由例外處理器回遮罩後的 500，不放行、也不清 Session。
function requireLogin(): void {
    static $checked = false;
    if ($checked) return;                       // 同一請求只查一次
    $id = (int)($_SESSION['user_id'] ?? 0);
    $fp = $_SESSION['account_fp'] ?? '';
    $ok = false;
    if ($id > 0 && is_string($fp) && $fp !== '') {
        $stmt = getDB()->prepare("SELECT id, name, email, password, group_id, role, status FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $u = $stmt->fetch();
        if ($u && $u['status'] === 'active' && hash_equals(wedding_fingerprint($u), $fp)) {
            $_SESSION['user_name'] = $u['name']; // 姓名改了即時更新，不必重新登入
            wedding_auth_row($u);
            $ok = true;
        }
    }
    if (!$ok) wedding_reject_login();
    $checked = true;

    // 首次登入設定（使用者 2026-10-18 決定）：佔位信箱帳號只能使用首次設定頁／API，其餘一律導向設定頁
    if (wedding_is_placeholder_email($u['email']) && !str_ends_with($_SERVER['SCRIPT_NAME'] ?? '', '/first_setup.php')) {
        if (wedding_is_api_request()) jsonErr('請先完成首次登入設定', 403);
        header('Location: /wedding/first_setup.php');
        exit;
    }
}

// 在交易內鎖定目前登入者的資料列，並確認仍是 active 且指紋與 Session 相符。
// 不符回 null：呼叫端須 rollback 並讓登入失效，不接受本次修改、也不重發指紋。
function wedding_lock_current_user(PDO $db): ?array {
    $stmt = $db->prepare("SELECT id, name, email, password, group_id, role, status FROM users WHERE id = ? FOR UPDATE");
    $stmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
    $u = $stmt->fetch();
    if (!$u || $u['status'] !== 'active') return null;
    if (!hash_equals(wedding_fingerprint($u), (string)($_SESSION['account_fp'] ?? ''))) return null;
    return $u;
}

// 取得目前登入使用者
function currentUser(): array {
    return [
        'id'       => $_SESSION['user_id']   ?? 0,
        'name'     => $_SESSION['user_name'] ?? '',
        'role'     => $_SESSION['user_role'] ?? '',
        'group_id' => $_SESSION['group_id']  ?? 0,
    ];
}

// 取得目前使用者所屬組別的權限設定（即時查資料庫，異動權限後馬上生效）
function currentPermissions(): array {
    static $perms = null;
    if ($perms === null) {
        $gid = (int)($_SESSION['group_id'] ?? 0);
        $stmt = getDB()->prepare("SELECT permissions FROM `groups` WHERE id = ?");
        $stmt->execute([$gid]);
        $row = $stmt->fetch();
        $perms = $row ? (json_decode($row['permissions'], true) ?: []) : [];
    }
    return $perms;
}

function hasPermission(string $module): bool {
    if ($module === 'cakes' && isAdmin()) return true;
    $perms = currentPermissions();
    return !empty($perms[$module]);
}

// 沒有權限時顯示的畫面
function denyAccess(): void {
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="zh-Hant"><head><meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
       . '<title>沒有權限 · 婚禮管理系統</title>'
       . '<link rel="stylesheet" href="/wedding/assets/css/main.css"></head><body>'
       . '<div class="login-wrap"><div class="login-box" style="text-align:center">'
       . '<div style="font-size:44px;color:#D9C6A5;margin-bottom:12px">&#128274;</div>'
       . '<div style="font-size:15px;margin-bottom:6px">沒有權限查看此頁面</div>'
       . '<div style="font-size:13px;color:#8A7D6A;margin-bottom:20px">請聯絡系統管理員開通權限</div>'
       . '<a class="btn" href="/wedding/logout.php">登出並重新登入</a>'
       . '</div></div></body></html>';
    exit;
}

// 限制頁面只能給有該功能權限的組別進入
function requirePermission(string $module): void {
    if (!hasPermission($module)) denyAccess();
}

// 是否為最高權限（鎖定）組別
function isAdmin(): bool {
    $gid = (int)($_SESSION['group_id'] ?? 0);
    $stmt = getDB()->prepare("SELECT is_locked FROM `groups` WHERE id = ?");
    $stmt->execute([$gid]);
    $row = $stmt->fetch();
    return (bool)($row && $row['is_locked']);
}

// 限制頁面只能給最高權限（鎖定組別）進入
function requireAdmin(): void {
    if (!isAdmin()) denyAccess();
}

// G14（2026-11-01）：登入後的首頁＝第一個有權限的功能頁，順序與側欄相同；只回傳下列固定站內路徑。
// 婚禮資料、帳號管理沿用各頁規則（只看最高權限）。都沒有權限時回 null，由呼叫端顯示無權限頁。
// 呼叫前須已通過 requireLogin()。
function wedding_home_url(): ?string {
    $pages = [
        ['guests',  '/wedding/pages/guests.php'],
        ['rsvp',    '/wedding/pages/rsvp.php'],
        ['seats',   '/wedding/pages/seats.php'],
        ['checkin', '/wedding/pages/checkin.php'],
        ['gift',    '/wedding/pages/gift.php'],
        ['cakes',   '/wedding/pages/cakes.php'],
        ['budget',  '/wedding/pages/budget.php'],
        ['wedding', '/wedding/pages/wedding.php'],
        ['account', '/wedding/pages/account.php'],
    ];
    foreach ($pages as [$key, $url]) {
        $allowed = in_array($key, ['wedding', 'account'], true) ? isAdmin() : hasPermission($key);
        if ($allowed) return $url;
    }
    return null;
}

// 是否具有編輯權限：沒有編輯權限只能查詢／查看詳細資料，
// 「新增」不受此限制，「修改既有資料」與「刪除」才受限制。
// 最高權限（鎖定）組別一律視為有編輯權限。
function hasEditPermission(): bool {
    if (isAdmin()) return true;
    $perms = currentPermissions();
    return !empty($perms['edit']);
}

// G37（2026-12-07）：座位變更（移入／移出／指派賓客）需「座位安排」＋「編輯權限」；
// 沒有編輯權限只能查看座位。最高權限（鎖定）組別一律可以。
function seat_edit_allowed(array $perms, bool $locked): bool {
    if ($locked) return true;
    return !empty($perms['seats']) && !empty($perms['edit']);
}

function hasSeatEditPermission(): bool {
    return seat_edit_allowed(currentPermissions(), isAdmin());
}

function requireSeatEditApi(): void {
    if (!hasSeatEditPermission()) jsonErr('沒有編輯權限，只能查看座位', 403);
}

// 給 api/*.php 用：沒有編輯權限時擋下修改／刪除等動作
function requireEditApi(): void {
    if (!hasEditPermission()) jsonErr('沒有編輯權限，請聯絡具有編輯權限的管理者', 403);
}

// 以下兩個是給 api/*.php 用的版本：一般頁面沒權限要顯示網頁，
// 但 API 要回傳 JSON，前端才能正常解析錯誤訊息，不能直接輸出 HTML
function requirePermissionApi(string $module): void {
    if (!hasPermission($module)) jsonErr('沒有權限使用此功能', 403);
}

function requireAdminApi(): void {
    if (!isAdmin()) jsonErr('沒有權限使用此功能', 403);
}

// 取得目前婚禮 ID（存在 session）
function currentWeddingId(): int {
    return (int)($_SESSION['wedding_id'] ?? 1);
}

// JSON 回應工具
function jsonOk(mixed $data = null): void {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'data' => $data]);
    exit;
}

function jsonErr(string $msg, int $code = 400, mixed $data = null): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $msg, 'data' => $data]);
    exit;
}

// CSRF token
function csrfToken(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function verifyCsrf(): void {
    $token = (string)($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $sess  = (string)($_SESSION['csrf'] ?? '');
    // Session 尚無 token 時一律拒絕（原寫法在兩邊都是空字串時會通過）
    if ($sess === '' || !hash_equals($sess, $token)) {
        jsonErr('CSRF 驗證失敗', 403);
    }
}

// 嬰兒座椅佔位調整（G5，2026-10-27 依使用者規則修正）：
// 回覆人數已包含寶寶。每桌除了一般座位另有 1 個嬰兒座椅專用位：
// 整桌有嬰兒座椅時，第一張放專用位、寶寶不佔一般座位 → 整桌少算 1 位；
// 第二張起，嬰兒座椅佔的就是寶寶本人的位置（已在回覆人數內），不再另加。
// 舊規則是 max(0, 張數−1)，第二張起每張多加 1 位，會把寶寶重複算一次。
// 回傳值加在「已占用」那一邊（容量本身不變）。主桌不套用（由呼叫端決定）。
function babySeatPenalty(int $babySeats): int {
    return $babySeats > 0 ? -1 : 0;
}

// 從前端傳來的 id 陣列整理成安全的正整數清單（去重、去 0），供批次操作使用
function sanitizeIdList(mixed $ids): array {
    if (!is_array($ids)) return [];
    $out = [];
    foreach ($ids as $v) {
        $n = (int)$v;
        if ($n > 0) $out[$n] = true;
    }
    return array_keys($out);
}

// 依傳入的順序，把桌次的 sort_order 重新編號（10, 20, 30...），只會動到屬於這場婚禮的桌次
function reorderTables(PDO $db, int $wid, array $orderedIds): void {
    $stmt = $db->prepare("UPDATE tables_setup SET sort_order=? WHERE id=? AND wedding_id=?");
    $order = 10;
    foreach ($orderedIds as $tid) {
        $stmt->execute([$order, (int)$tid, $wid]);
        $order += 10;
    }
}
