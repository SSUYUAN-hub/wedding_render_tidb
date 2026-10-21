<?php
require_once __DIR__ . '/includes/rate_limit.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['ok' => false, 'error' => '無效請求']);
    exit;
}

$wid   = 1;
$db    = getDB();
$name  = trim($_POST['name'] ?? '');
$phone = trim($_POST['phone'] ?? '');

if (!$name || !$phone) {
    echo json_encode(['ok' => false, 'error' => '請輸入姓名與電話']);
    exit;
}

// 電話用「後四碼」比對即可，避免要求賓客輸入完整電話；比對邏輯放在 PHP 端，
// 避免依賴特定 MySQL 版本才有的正規表示式函式
$phoneTail = substr(preg_replace('/\D/', '', $phone), -4);
if (strlen($phoneTail) < 4) {
    echo json_encode(['ok' => false, 'error' => '請輸入電話後四碼以上']);
    exit;
}

// 限速（第 4c 批）L6：同一姓名＋同一 IP，10 分鐘查無資料 5 次 → 暫停 10 分鐘（不設 IP 總數，避免現場共用 Wi-Fi 連帶影響）
$rlIp = rl_client_ip();
$rl = null;
if ($rlIp !== null) {
    try {
        $rl = rl_begin('lookup_name_ip', rl_norm($name) . '|' . $rlIp, 5, 600, 600);
    } catch (RateLimitUnavailable $e) {
        rl_json_503($e);
    }
    if (!$rl['ok']) rl_json_429($rl['retry'], '查詢次數過多，請 ' . rl_minutes($rl['retry']) . ' 分鐘後再試，或洽現場工作人員協助');
}

// 第 4b 批（2026-10-18）：公開查詢不回傳桌次（計畫書第 9 節）；畫面本來就未顯示
$stmt = $db->prepare("SELECT g.*
    FROM guests g
    WHERE g.wedding_id = ?
      AND g.rsvp_status = 'confirmed'
      AND (g.name = ? OR g.rsvp_name = ?)");   // N2（2026-10-21）：表單填寫的姓名也可查
$stmt->execute([$wid, $name, $name]);
$candidates = $stmt->fetchAll();

$guest = null;
foreach ($candidates as $c) {
    $tail = substr(preg_replace('/\D/', '', $c['phone'] ?? ''), -4);
    if ($tail !== '' && $tail === $phoneTail) {
        $guest = $c;
        break;
    }
}

if ($rl !== null) {
    try { rl_finish($rl['tok'], $guest === null); } catch (Throwable $e) { wedding_log('RATE_LIMIT', $e); }
}

if (!$guest) {
    echo json_encode(['ok' => false, 'error' => '查無符合的資料，請確認姓名與電話是否為填寫問卷時留的資訊，或洽現場工作人員協助']);
    exit;
}

$mealLabel = '葷食';
if ($guest['meal_pref'] === 'vegetarian') $mealLabel = '素食';
elseif ($guest['meal_pref'] === 'mixed')  $mealLabel = '葷 ' . (int)$guest['meat_count'] . ' 人／素 ' . (int)$guest['veg_count'] . ' 人';

$eventLabel = $guest['event_type'] === 'full' ? '證婚＋晚宴' : '僅晚宴';

echo json_encode([
    'ok' => true,
    'data' => [
        'name'           => $guest['name'],
        'headcount'      => (int)$guest['headcount'],
        'event_type'     => $eventLabel,
        'meal'           => $mealLabel,
        'baby_seat'      => $guest['baby_seat'] ? (int)$guest['baby_seat_count'] : 0,
        'mail_invite'    => (bool)$guest['mail_invite'],
        'note'           => $guest['note'] ?: '',
        'checked_in'     => (bool)$guest['checked_in'],
        'checkin_token'  => $guest['checkin_token'],
    ],
]);
