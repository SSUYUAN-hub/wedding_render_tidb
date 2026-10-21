<?php
// N3 L1（2026-10-21）：賓客修改紀錄。只記回覆／改狀態／匹配／移除標籤四種事件，
// 必須在呼叫端的同一個交易內寫入（資料與紀錄一起成功或一起失敗）。
// detail 只收白名單欄位的前後值；不記 Session、CSRF、報到碼、推播端點、密碼或整份請求。

const GUEST_LOG_FIELDS = [
    'rsvp_status', 'not_in_list', 'name', 'rsvp_name', 'phone', 'headcount', 'event_type',
    'meal_pref', 'meat_count', 'veg_count', 'baby_seat', 'baby_seat_count',
    'mail_invite', 'mail_recipient', 'mail_address', 'note',
];

/**
 * @param string $source 'form'（賓客表單）或 'admin'（後台）
 * @param string $action 'reply'｜'status'｜'merge'｜'unflag'
 * @param array  $detail ['changes'=>[欄位=>[舊,新]], 其他說明鍵…]；changes 只保留白名單欄位
 */
function guest_log(PDO $db, int $wid, ?int $gid, ?string $guestName, string $source, ?int $userId, string $action, array $detail = []): void {
    if (!in_array($source, ['form', 'admin'], true)) throw new InvalidArgumentException('guest_log source');
    if (!in_array($action, ['reply', 'status', 'merge', 'unflag'], true)) throw new InvalidArgumentException('guest_log action');
    if (isset($detail['changes']) && is_array($detail['changes'])) {
        $detail['changes'] = array_intersect_key($detail['changes'], array_flip(GUEST_LOG_FIELDS));
    }
    $json = $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE) : null;
    $db->prepare("INSERT INTO guest_logs (wedding_id, guest_id, guest_name, source, user_id, action, detail, created_at)
                  VALUES (?,?,?,?,?,?,?,NOW())")
       ->execute([$wid, $gid, $guestName === null ? null : mb_substr($guestName, 0, 50), $source, $userId, $action, $json]);
}

/** 比較兩筆資料的白名單欄位，回傳 [欄位=>[舊,新]]（只列有變動的） */
function guest_log_diff(array $old, array $new): array {
    $out = [];
    foreach (GUEST_LOG_FIELDS as $f) {
        if (!array_key_exists($f, $new)) continue;
        $o = $old[$f] ?? null; $n = $new[$f];
        if ((string)($o ?? "\0") !== (string)($n ?? "\0")) $out[$f] = [$o, $n];
    }
    return $out;
}
