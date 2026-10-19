#!/bin/sh
# 容器啟動前的設定預檢：設定錯誤時拒絕啟動（預檢只輸出分類與 OK 摘要，不輸出設定值）
set -e
if ! php /var/www/html/wedding/bin/check_config.php; then
    echo "[wedding] 設定預檢失敗，容器不啟動" >&2
    exit 1
fi
# 2026-10-19（v2.1）：依 APP_ORIGIN（預檢已驗證格式）產生網站虛擬主機的對外網址設定，
# 讓 Apache 自己產生的轉址（/ → /wedding/、補斜線）使用對外的協定、主機與埠，而不是容器內部的 http 與 PORT。
# 埠號一律寫出（未寫時 https→443、http→80；Apache 對預設埠不會顯示在網址上）。
# Dockerfile 已在虛擬主機內 IncludeOptional 此檔；產生失敗或語法檢查失敗即拒絕啟動。
rm -f /etc/apache2/conf-enabled/zz-wedding-origin.conf   # 上一版產生的全域設定（精確路徑）
CONF=/etc/apache2/wedding-origin.conf
if ! php -r '
    require "/var/www/html/wedding/includes/env.php";
    $p = parse_url(app_origin());
    $port = $p["port"] ?? ($p["scheme"] === "https" ? 443 : 80);
    echo "ServerName {$p["scheme"]}://{$p["host"]}:{$port}\nUseCanonicalName On\n";
' > "$CONF" || [ ! -s "$CONF" ]; then
    echo "[wedding] 無法產生對外網址設定，容器不啟動" >&2
    exit 1
fi
# 2026-10-19（D1）：測試期間密碼鎖。SITE_LOCK_HTPASSWD 未設定或空白 → 不上鎖；
# 有值則必須是「帳號:bcrypt 雜湊」，格式不符即拒絕啟動（不會默默不上鎖）。健康檢查不鎖。不輸出雜湊。
LOCK_CONF=/etc/apache2/wedding-lock.conf
LOCK_HT=/etc/apache2/wedding-lock.htpasswd
rm -f "$LOCK_CONF" "$LOCK_HT"
if [ -n "${SITE_LOCK_HTPASSWD:-}" ]; then
    if ! php -r 'exit(preg_match("/^[A-Za-z0-9]{1,32}:\\$2[yb]\\$(0[4-9]|1[0-9])\\$[.\\/A-Za-z0-9]{53}$/", getenv("SITE_LOCK_HTPASSWD")) ? 0 : 1);'; then
        echo "[wedding] SITE_LOCK_HTPASSWD 格式不正確（需為 帳號:bcrypt 雜湊），容器不啟動" >&2
        exit 1
    fi
    printf '%s\n' "$SITE_LOCK_HTPASSWD" > "$LOCK_HT"
    chown root:www-data "$LOCK_HT"
    chmod 640 "$LOCK_HT"
    cat > "$LOCK_CONF" <<'LOCKEOF'
<Location "/wedding">
    # 2026-10-19：與原本 vendor／bin／includes／敏感副檔名的禁止規則「兩者都要通過」，帶測試帳密仍不能讀這些檔案
    AuthMerging And
    AuthType Basic
    AuthName "Wedding test"
    AuthBasicProvider file
    AuthUserFile /etc/apache2/wedding-lock.htpasswd
    Require valid-user
</Location>
<Location "/wedding/healthz.php">
    Require all granted
</Location>
LOCKEOF
    echo "[wedding] 測試密碼鎖：啟用（健康檢查除外）"
fi
if ! apache2ctl -t; then
    echo "[wedding] Apache 設定檢查失敗，容器不啟動" >&2
    exit 1
fi
exec docker-php-entrypoint "$@"
