<?php
// 第 4b 批（2026-10-18）：流程與訊息不變；加入來源檢查、欄位檢查、比對憑證驗證
// 2026-10-19：交易內先依 rsvp_resolve 判斷（已填寫 → 姓名＋電話精確對應 → 原本姓名比對），使用者決定
// 2026-10-21（N3）：三種寫入路徑都記回覆時間 rsvp_replied_at，並在同一交易寫一筆「表單回覆」修改紀錄；判斷順序與訊息不變
require_once __DIR__ . '/includes/rsvp_ticket.php';
require_once __DIR__ . '/includes/rsvp_gate.php';
require_once __DIR__ . '/includes/rate_limit.php';
require_once __DIR__ . '/includes/guest_log.php';
require_once __DIR__ . '/includes/cakes.php';
if (session_status() === PHP_SESSION_NONE) session_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['ok' => false, 'error' => '無效請求']);
    exit;
}
if (!rsvp_same_origin(true)) rsvp_reload('頁面已過期，請重新整理後再填寫');
// 限速（第 4c 批）L7：同一 IP 10 分鐘送出 60 次
try { $rl = rl_hit('rsvp_submit_ip', rl_client_ip(), 60, 600); } catch (RateLimitUnavailable $e) { rl_json_503($e); }
if (!$rl['ok']) rl_json_429($rl['retry'], '操作太頻繁，請稍後再試');

$wid        = 1;
$db         = getDB();
rsvp_require_open($db, $wid);
$name       = trim($_POST['name']  ?? '');
$phone      = trim($_POST['phone'] ?? '');
$count      = (int)($_POST['count'] ?? 1);
$count_other= (int)($_POST['count_other'] ?? 0);
$meal       = $_POST['meal'] ?? 'normal';
$meat_count = (int)($_POST['meat_count'] ?? 0);
$veg_count  = (int)($_POST['veg_count']  ?? 0);
$baby_seat  = isset($_POST['baby_seat']) && $_POST['baby_seat'] === '1' ? 1 : 0;
$baby_seat_count = $baby_seat ? (int)($_POST['baby_seat_count'] ?? 1) : 0;
$mail_invite    = isset($_POST['mail_invite']) && $_POST['mail_invite'] === '1' ? 1 : 0;
$mail_recipient = $mail_invite ? trim($_POST['mail_recipient'] ?? '') : '';
$mail_address   = $mail_invite ? trim($_POST['mail_address'] ?? '') : '';
$event_type = $_POST['event_type'] ?? 'dinner';
$note       = trim($_POST['note'] ?? '');
$matched_guest_id = (int)($_POST['matched_guest_id'] ?? 0);
$matched_ticket   = (string)($_POST['matched_ticket'] ?? '');

if ($count === 7) $count = $count_other > 0 ? $count_other : 7;

if (!$name)  { echo json_encode(['ok'=>false,'error'=>'請填寫您的姓名']); exit; }
if (!$phone) { echo json_encode(['ok'=>false,'error'=>'請填寫聯絡電話']); exit; }
if (!preg_match('/^09\d{8}$/', $phone)) {
    echo json_encode(['ok'=>false,'error'=>'請輸入正確的手機號碼（09開頭，共10碼數字）']);
    exit;
}
if ($meal === 'mixed' && ($meat_count + $veg_count) !== $count) {
    echo json_encode(['ok'=>false,'error'=>'葷食和素食人數合計須等於出席人數（'.$count.' 人）']);
    exit;
}
if ($mail_invite && (!$mail_recipient || !$mail_address)) {
    echo json_encode(['ok'=>false,'error'=>'請填寫紙本喜帖的收件人與寄送地址']);
    exit;
}

// 欄位檢查（X2）：上限依現有表單設定，只擋畫面不可能送出的值
$len = fn ($s) => mb_strlen($s, 'UTF-8');
if (!in_array($meal, ['normal', 'vegetarian', 'mixed'], true)
    || !in_array($event_type, ['full', 'dinner'], true)
    || $count < 1 || $count > 99
    || $meat_count < 0 || $meat_count > 99 || $veg_count < 0 || $veg_count > 99
    || ($baby_seat && ($baby_seat_count < 1 || $baby_seat_count > 10))
    || $len($name) > 50 || $len($mail_recipient) > 50 || $len($mail_address) > 255 || $len($note) > 500) {
    echo json_encode(['ok'=>false,'error'=>'資料格式不正確，請重新整理後再填寫']);
    exit;
}

// 有指定名單中的某一筆時，必須持有比對時取得、仍在 2 小時內的憑證；否則不寫入、要求重新載入
if ($matched_guest_id && !rsvp_ticket_verify($matched_ticket, $wid, $name, $matched_guest_id)) {
    rsvp_reload('填寫時間已超過 2 小時，請重新整理頁面後再填寫一次');
}

$meat = $meal === 'mixed' ? $meat_count : ($meal === 'normal' ? $count : 0);
$veg  = $meal === 'mixed' ? $veg_count  : ($meal === 'vegetarian' ? $count : 0);

// 問題 2（2026-10-18）：比對更新／同姓名同電話檢查／新增放進同一交易，先鎖定婚禮資料列，
// 讓同時送出的請求依序處理。判斷順序、訊息與寫入內容與原本相同。
$write = function () use ($db, $wid, $name, $phone, $event_type, $meal, $meat, $veg, $count, $baby_seat,
                         $baby_seat_count, $mail_invite, $mail_recipient, $mail_address, $note, $matched_guest_id): array {
    // 第 1、2 步（2026-10-19）：先擋已填寫；姓名＋電話精確相符的預建待回覆者一律對應這筆，
    // 不採用前端送來的 matched_guest_id（送空 id 或其他同名 id 都不能繞過）
    $res = rsvp_resolve($db, $wid, $name, $phone);
    // 修改紀錄用：本次表單寫入的白名單欄位值
    $newVals = ['rsvp_status' => 'confirmed', 'phone' => $phone, 'event_type' => $event_type, 'meal_pref' => $meal,
        'meat_count' => $meat, 'veg_count' => $veg, 'headcount' => $count, 'baby_seat' => $baby_seat,
        'baby_seat_count' => $baby_seat_count, 'mail_invite' => $mail_invite, 'mail_recipient' => $mail_recipient,
        'mail_address' => $mail_address, 'note' => $note];
    if ($res['type'] === 'already')   return ['ok' => false, 'error' => RSVP_ALREADY_MSG];
    if ($res['type'] === 'dup_exact') return ['ok' => false, 'error' => RSVP_DUP_MSG];
    if ($res['type'] === 'exact') {
        $chk = $db->prepare("SELECT * FROM guests WHERE id=? AND wedding_id=? AND rsvp_status='pending' AND not_in_list=0 AND name=? AND phone=? LIMIT 1");
        $chk->execute([$res['id'], $wid, $name, $phone]);
        $existing = $chk->fetch();
        if (!$existing) return ['ok' => false, 'error' => '系統忙碌，請稍後再試'];
        $checkin_token = $existing['checkin_token'] ?: bin2hex(random_bytes(10));
        $stmt = $db->prepare("UPDATE guests SET
            checkin_token=?, phone=?, rsvp_status='confirmed', event_type=?, meal_pref=?,
            meat_count=?, veg_count=?, headcount=?, baby_seat=?, baby_seat_count=?,
            mail_invite=?, mail_recipient=?, mail_address=?, note=?, rsvp_replied_at=NOW()
            WHERE id=? AND wedding_id=? AND rsvp_status='pending' AND not_in_list=0 AND name=? AND phone=?");
        $stmt->execute([
            $checkin_token, $phone, $event_type, $meal,
            $meat, $veg, $count, $baby_seat, $baby_seat_count,
            $mail_invite, $mail_recipient, $mail_address, $note,
            $existing['id'], $wid, $name, $phone,
        ]);
        if ($stmt->rowCount() !== 1) return ['ok' => false, 'error' => '系統忙碌，請稍後再試'];   // 不改走新增
        guest_log($db, $wid, (int)$existing['id'], $name, 'form', null, 'reply',
            ['path' => 'list_phone', 'changes' => guest_log_diff($existing, $newVals)]);
        return ['ok' => true, 'checkin_token' => $checkin_token];
    }

    // 第 3 步：原本的姓名比對——比對到賓客名單裡的既有紀錄：更新這一筆，不新增
    if ($matched_guest_id) {
        $chk = $db->prepare("SELECT * FROM guests WHERE id=? AND wedding_id=? AND rsvp_status='pending' AND not_in_list=0 AND name=? LIMIT 1");
        $chk->execute([$matched_guest_id, $wid, $name]);
        $existing = $chk->fetch();
        if ($existing) {
            $checkin_token = $existing['checkin_token'] ?: bin2hex(random_bytes(10));
            $stmt = $db->prepare("UPDATE guests SET
                checkin_token=?, phone=?, rsvp_status='confirmed', event_type=?, meal_pref=?,
                meat_count=?, veg_count=?, headcount=?, baby_seat=?, baby_seat_count=?,
                mail_invite=?, mail_recipient=?, mail_address=?, note=?, rsvp_replied_at=NOW()
                WHERE id=? AND wedding_id=? AND rsvp_status='pending' AND not_in_list=0 AND name=?");
            $stmt->execute([
                $checkin_token, $phone, $event_type, $meal,
                $meat, $veg, $count, $baby_seat, $baby_seat_count,
                $mail_invite, $mail_recipient, $mail_address, $note,
                $existing['id'], $wid, $name,
            ]);
            if ($stmt->rowCount() === 1) {
                guest_log($db, $wid, (int)$existing['id'], $name, 'form', null, 'reply',
                    ['path' => 'list_name', 'changes' => guest_log_diff($existing, $newVals)]);
                return ['ok' => true, 'checkin_token' => $checkin_token];
            }
            // 同時被其他請求處理掉：視同比對失效，往下走原本流程
        }
        // 比對失效（例如名單已被其他方式處理），往下走一般新增流程
    }

    // （原本新增前的姓名＋電話重複查詢，已由最前面的 rsvp_resolve 取代）

    $checkin_token = bin2hex(random_bytes(10));

    $stmt = $db->prepare("INSERT INTO guests
        (wedding_id, checkin_token, name, phone, relation, rsvp_status, event_type, meal_pref, meat_count, veg_count, headcount, baby_seat, baby_seat_count, mail_invite, mail_recipient, mail_address, note, not_in_list, rsvp_replied_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,NOW())");
    $stmt->execute([
        $wid, $checkin_token, $name, $phone,
        '', // 已移除手動選邊，沒有比對到名單的新賓客暫不分類，之後在賓客管理手動補
        'confirmed',
        $event_type,
        $meal,
        $meat,
        $veg,
        $count,
        $baby_seat,
        $baby_seat_count,
        $mail_invite,
        $mail_recipient,
        $mail_address,
        $note,
    ]);
    $newGuestId = (int)$db->lastInsertId();
    cake_default_for_new_guest($db, $wid, $newGuestId);
    guest_log($db, $wid, $newGuestId, $name, 'form', null, 'reply',
        ['path' => 'new', 'changes' => guest_log_diff([], $newVals + ['not_in_list' => 1])]);

    return ['ok' => true, 'checkin_token' => $checkin_token];
};

$db->beginTransaction();
try {
    $lk = $db->prepare("SELECT id, rsvp_enabled FROM weddings WHERE id=? FOR UPDATE");
    $lk->execute([$wid]);
    $lockedWedding = $lk->fetch();
    if (!$lockedWedding) {
        $db->rollBack();
        echo json_encode(['ok' => false, 'error' => '無效請求']);
        exit;
    }
    // 與管理者儲存同一婚禮列互斥，避免先通過檢查、關閉後仍寫入。
    if (!rsvp_is_open($lockedWedding)) {
        $db->rollBack();
        rsvp_closed_json();
    }
    $resp = $write();
    if ($resp['ok']) $db->commit(); else $db->rollBack();
} catch (PDOException $e) {
    if ($db->inTransaction()) $db->rollBack();
    if (in_array((int)($e->errorInfo[1] ?? 0), [1205, 1213], true)) {   // 鎖等待逾時／死鎖：不改走新增
        echo json_encode(['ok' => false, 'error' => '系統忙碌，請稍後再試']);
        exit;
    }
    throw $e;
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
}
echo json_encode($resp);
