#!/bin/sh
# 容器啟動前的設定預檢：設定錯誤時拒絕啟動（預檢只輸出分類與 OK 摘要，不輸出設定值）
set -e
if ! php /var/www/html/wedding/bin/check_config.php; then
    echo "[wedding] 設定預檢失敗，容器不啟動" >&2
    exit 1
fi
# 2026-10-19：以 APP_ORIGIN（預檢已驗證格式，只含 協定://主機[:埠]）設定 Apache 的本站網址，
# 讓 Apache 自己產生的轉址（/ → /wedding/、補斜線）使用對外網址，而不是容器內部的 http 與埠號（Render 為 10000）
ORIGIN=$(php -r 'require "/var/www/html/wedding/includes/env.php"; echo app_origin();')
if [ -z "$ORIGIN" ]; then
    echo "[wedding] 無法取得 APP_ORIGIN，容器不啟動" >&2
    exit 1
fi
printf 'ServerName %s\nUseCanonicalName On\n' "$ORIGIN" > /etc/apache2/conf-enabled/zz-wedding-origin.conf
exec docker-php-entrypoint "$@"
