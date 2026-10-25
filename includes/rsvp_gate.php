<?php
// 問卷開關：只控制公開回覆，不影響管理者維護或報到。
const RSVP_CLOSED_MSG = '出席回覆已截止，謝謝您的關心與祝福';

function rsvp_is_open(array $wedding): bool {
    // 缺少資料或非預期值時不放行；資料庫遷移必須先於新版程式部署。
    return isset($wedding['rsvp_enabled']) && in_array($wedding['rsvp_enabled'], [1, '1', true], true);
}

function rsvp_require_open(PDO $db, int $wid): void {
    $st = $db->prepare('SELECT rsvp_enabled FROM weddings WHERE id=?');
    $st->execute([$wid]);
    if (!rsvp_is_open($st->fetch() ?: [])) rsvp_closed_json();
}

function rsvp_closed_json(): void {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'closed' => true, 'reload' => true, 'error' => RSVP_CLOSED_MSG], JSON_UNESCAPED_UNICODE);
    exit;
}
