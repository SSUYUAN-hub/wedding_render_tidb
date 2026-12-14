#!/bin/sh
set -eu
umask 077
CNF=$(mktemp); ERR=$(mktemp)
trap 'rm -f "$CNF" "$ERR"' EXIT
case ${1:-} in
 tidb) cp /cnf/admin.cnf "$CNF"; DB=wedding; CLIENT=mysql; SQL=/sql/migrations/20261214_gallery_medium.sql;;
 local) PF=${MARIADB_ROOT_PASSWORD_FILE:-}; [ -n "$PF" ] && [ -r "$PF" ] || { echo '缺少本機密碼檔'; exit 2; }; printf '[client]\nuser=root\npassword=%s\n' "$(cat "$PF")" > "$CNF"; DB=${GA37_DB:-wedding_demo}; CLIENT=mariadb; SQL=$(dirname "$0")/20261214_gallery_medium.sql;;
 *) echo '用法：ga37_apply.sh local 或 tidb'; exit 2;;
esac
M="$CLIENT --defaults-extra-file=$CNF --default-character-set=utf8mb4"
HAS=$($M -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_name IN ('gallery_albums','gallery_photos','gallery_members','gallery_album_acl','gallery_download_logs')" 2>"$ERR") || exit 6
[ "$HAS" = 5 ] || { echo '須先完成GA1五表；停止'; exit 3; }
COLS=$($M -N -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='$DB' AND table_name='gallery_photos' AND column_name IN ('medium_key','medium_sha256','medium_width','medium_height')" 2>"$ERR") || exit 6
[ "$COLS" = 0 ] || { echo "中尺寸欄位已存在（$COLS/4），拒絕重複遷移"; exit 3; }
BEFORE=$($M -N "$DB" -e 'SELECT COUNT(*) FROM gallery_photos' 2>"$ERR") || exit 6
$M "$DB" < "$SQL" 2>"$ERR" || { echo 'GA37遷移未完成，請依備份核對（可能已新增部分欄位）'; exit 6; }
COLS=$($M -N -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='$DB' AND table_name='gallery_photos' AND column_name IN ('medium_key','medium_sha256','medium_width','medium_height')" 2>"$ERR") || exit 6
AFTER=$($M -N "$DB" -e 'SELECT COUNT(*) FROM gallery_photos' 2>"$ERR") || exit 6
[ "$COLS" = 4 ] && [ "$BEFORE" = "$AFTER" ] || { echo "GA37遷移結果不符（欄位$COLS/4、照片$BEFORE→$AFTER）"; exit 6; }
echo "GA37遷移完成：gallery_photos新增4個中尺寸欄位；照片$AFTER筆未變"
