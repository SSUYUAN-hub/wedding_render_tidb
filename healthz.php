<?php
// 健康檢查：預設只確認 PHP 存活；?db=1 另確認資料庫可連線。不輸出任何設定或錯誤細節。
require_once __DIR__ . '/includes/db.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_GET['db'] ?? '') !== '1') { echo '{"ok":true}'; exit; }
try {
    getDB()->query('SELECT 1')->fetchColumn();
    echo '{"ok":true,"db":true}';
} catch (Throwable $e) {
    http_response_code(503);
    echo '{"ok":false,"db":false}';
}
