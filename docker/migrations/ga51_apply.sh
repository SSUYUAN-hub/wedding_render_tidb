#!/bin/sh
# GA51 migration (photo names). Production execution belongs to the human operator:
#   mysql:8.4 client container, /sql = project docker (read-only), /cnf = private\tidb (read-only): sh /sql/migrations/ga51_apply.sh tidb
# Adds columns + a counter table, then numbers existing albums/photos in one transaction. Photo rows are counted before/after.
set -eu
umask 077
MODE=${1:-}
CNF=$(mktemp); ERR=$(mktemp)
trap 'rm -f "$CNF" "$ERR"' EXIT
if [ "$MODE" = tidb ]; then
 cp /cnf/admin.cnf "$CNF"; M="mysql --defaults-extra-file=$CNF --default-character-set=utf8mb4"; DB=wedding; SQL=/sql/migrations/20261215_gallery_photo_names.sql
elif [ "$MODE" = local ]; then
 PF=${MARIADB_ROOT_PASSWORD_FILE:-}; [ -n "$PF" ] && [ -r "$PF" ] || { echo '找不到本機密碼檔，停止'; exit 2; }
 printf '[client]\nuser=root\npassword=%s\n' "$(cat "$PF")" > "$CNF"; M="mariadb --defaults-extra-file=$CNF --default-character-set=utf8mb4"; DB=${GA51_DB:-wedding_demo}; SQL=$(dirname "$0")/20261215_gallery_photo_names.sql
else echo '用法：ga51_apply.sh local 或 tidb'; exit 2
fi
fail(){ code=$(grep -o 'ERROR [0-9]*' "$ERR" 2>/dev/null | tail -1 || true); echo "GA51 停止：$1（${code:-未知錯誤}），請保留備份並核對狀態"; exit 6; }
HAS=$($M -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_name IN ('gallery_albums','gallery_photos')" 2>"$ERR") || fail '檢查相簿表'
[ "$HAS" = 2 ] || { echo '找不到相簿表，未做任何變更'; exit 3; }
COLS=$($M -N -e "SELECT (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='$DB' AND ((table_name='gallery_albums' AND column_name IN ('code','next_photo_no')) OR (table_name='gallery_photos' AND column_name IN ('photo_no','name_date','name_date_source'))))+(SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_name='gallery_album_codes')" 2>"$ERR") || fail '檢查欄位'
[ "$COLS" = 0 ] || { echo "已有部分 GA51 結構（$COLS/6），拒絕重複遷移，未做任何變更"; exit 3; }
BEFORE=$($M -N "$DB" -e 'SELECT CONCAT(COUNT(*),"/",(SELECT COUNT(*) FROM gallery_albums)) FROM gallery_photos' 2>"$ERR") || fail '計算筆數'
$M "$DB" < "$SQL" 2>"$ERR" || fail '套用遷移（結構可能已部分新增）'
AFTER=$($M -N "$DB" -e 'SELECT CONCAT(COUNT(*),"/",(SELECT COUNT(*) FROM gallery_albums)) FROM gallery_photos' 2>"$ERR") || fail '計算筆數'
LEFT=$($M -N "$DB" -e 'SELECT (SELECT COUNT(*) FROM gallery_photos WHERE photo_no IS NULL)+(SELECT COUNT(*) FROM gallery_albums WHERE code IS NULL)' 2>"$ERR") || fail '核對編號'
[ "$BEFORE" = "$AFTER" ] && [ "$LEFT" = 0 ] || { echo "GA51 結果不符（照片/相簿 $BEFORE → $AFTER，未編號 $LEFT）"; exit 6; }
echo "GA51 遷移完成：相簿代碼與照片流水號已建立（照片/相簿 $AFTER 筆未變）；拍攝日期由背景處理陸續補上"
