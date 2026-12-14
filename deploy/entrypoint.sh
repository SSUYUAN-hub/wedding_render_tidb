#!/bin/sh
# 容器啟動前的設定預檢：設定錯誤時拒絕啟動（預檢只輸出分類與 OK 摘要，不輸出設定值）
set -e
# 2026-10-19（P2-2）：Render Secret File 只開放 root 與群組 1000 讀取，網頁執行身分 www-data 讀不到推播私鑰。
# VAPID_PRIVATE_KEY_FILE 指向 /etc/secrets/ 底下時：只複製這一個檔案到 /run/wedding-secrets/
# （目錄 root:www-data 750、檔案 root:www-data 640；不改來源權限），全部成功才把本次啟動的路徑改指向副本。
# 推播開關與預檢共用 env_bool()：true 準備失敗 → 拒絕啟動；false 準備失敗 → 只警告、推播維持停用、網站照常啟動；
# 開關或其他設定本身有誤 → 這裡不判斷，交由下方預檢拒絕。不輸出私鑰內容。
case "${VAPID_PRIVATE_KEY_FILE:-}" in
  /etc/secrets/*)
    PK_SRC=$VAPID_PRIVATE_KEY_FILE
    PK_DIR=/run/wedding-secrets
    PK_DST=$PK_DIR/vapid_private.pem
    PUSH_ON=$(php -r 'require "/var/www/html/wedding/includes/env.php"; echo env_bool("PUSH_ENABLED", false) ? "1" : "0";' 2>/dev/null) || PUSH_ON="?"
    rm -f "$PK_DST" "$PK_DST.tmp"
    if { [ -f "$PK_SRC" ] && [ -r "$PK_SRC" ] && [ -s "$PK_SRC" ] \
         && (umask 077; mkdir -p "$PK_DIR") && chown root:www-data "$PK_DIR" && chmod 750 "$PK_DIR" \
         && (umask 077; cp "$PK_SRC" "$PK_DST.tmp") && chown root:www-data "$PK_DST.tmp" && chmod 640 "$PK_DST.tmp" \
         && mv -f "$PK_DST.tmp" "$PK_DST"; } 2>/dev/null; then
        export VAPID_PRIVATE_KEY_FILE="$PK_DST"
        echo "[wedding] 推播私鑰：已準備供網站讀取"
    else
        rm -f "$PK_DST" "$PK_DST.tmp"
        if [ "$PUSH_ON" = 1 ]; then
            echo "[wedding] 推播私鑰無法準備（PUSH_ENABLED=true），容器不啟動" >&2
            exit 1
        elif [ "$PUSH_ON" = 0 ]; then
            echo "[wedding] 警告：推播私鑰無法準備；推播維持停用，網站照常啟動" >&2
        fi
    fi
    ;;
esac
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
if [ "${GALLERY_WORKER_ENABLED:-false}" = true ]; then
    if ! php -r 'require "/var/www/html/wedding/includes/gallery/config.php"; gallery_writer_config();'; then
        echo '[wedding] 相簿背景處理設定不完整，停止啟動' >&2
        exit 1
    fi
    su -s /bin/sh www-data -c 'php /var/www/html/wedding/bin/gallery_worker.php' &
    GALLERY_PID=$!
    docker-php-entrypoint "$@" &
    WEB_PID=$!
    stop_gallery(){ kill -TERM "$GALLERY_PID" "$WEB_PID" 2>/dev/null || true; wait "$GALLERY_PID" "$WEB_PID" 2>/dev/null || true; }
    trap 'stop_gallery; exit 0' TERM INT
    while kill -0 "$GALLERY_PID" 2>/dev/null && kill -0 "$WEB_PID" 2>/dev/null; do sleep 2; done
    stop_gallery
    echo '[wedding] 網頁或相簿背景處理停止，容器結束以便重新啟動' >&2
    exit 1
fi
exec docker-php-entrypoint "$@"
