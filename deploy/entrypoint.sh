#!/bin/sh
# 容器啟動前的設定預檢：設定錯誤時拒絕啟動（預檢只輸出分類與 OK 摘要，不輸出設定值）
set -e
if ! php /var/www/html/wedding/bin/check_config.php; then
    echo "[wedding] 設定預檢失敗，容器不啟動" >&2
    exit 1
fi
exec docker-php-entrypoint "$@"
