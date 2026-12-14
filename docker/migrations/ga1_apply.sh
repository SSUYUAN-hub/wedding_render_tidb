#!/bin/sh
# Operator runs production migrations only after backup. DDL is not transactional.
set -eu
umask 077
MODE=${1:-}
CNF=$(mktemp); ERR=$(mktemp)
trap 'rm -f "$CNF" "$ERR"' EXIT
if [ "$MODE" = tidb ]; then
 cp /cnf/admin.cnf "$CNF"
 DB=wedding; CLIENT=mysql; SQL=/sql/migrations/20261212_gallery_schema.sql
elif [ "$MODE" = local ]; then
 PF=${MARIADB_ROOT_PASSWORD_FILE:-}
 [ -n "$PF" ] && [ -r "$PF" ] || { echo '找不到本機密碼檔，停止'; exit 2; }
 printf '[client]\nuser=root\npassword=%s\n' "$(cat "$PF")" > "$CNF"
 DB=wedding_demo; CLIENT=mariadb; SQL=$(dirname "$0")/20261212_gallery_schema.sql
else echo '用法：ga1_apply.sh local 或 tidb'; exit 2
fi
M="$CLIENT --defaults-extra-file=$CNF --default-character-set=utf8mb4"
fail(){ echo "GA1 停止：$1；DDL 可能部分完成，請依備份核對，不要盲目重跑"; exit 6; }
HAS=$($M -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_name IN ('gallery_albums','gallery_photos','gallery_members','gallery_album_acl','gallery_download_logs')" 2>"$ERR") || fail '結構檢查失敗'
[ "$HAS" = 0 ] || { echo '已存在部分或全部相簿表，拒絕重複遷移'; exit 3; }
$M "$DB" < "$SQL" 2>"$ERR" || fail '結構遷移未完成'
HAS=$($M -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_name IN ('gallery_albums','gallery_photos','gallery_members','gallery_album_acl','gallery_download_logs')" 2>"$ERR") || fail '核對失敗'
[ "$HAS" = 5 ] || fail '新增表數不是 5'
ROWS=$($M -N "$DB" -e 'SELECT (SELECT COUNT(*) FROM gallery_albums)+(SELECT COUNT(*) FROM gallery_photos)+(SELECT COUNT(*) FROM gallery_members)+(SELECT COUNT(*) FROM gallery_album_acl)+(SELECT COUNT(*) FROM gallery_download_logs)' 2>"$ERR") || fail '張數核對失敗'
[ "$ROWS" = 0 ] || fail '新增表非空'
echo 'GA1 遷移完成：新增 5 個空相簿表；原有資料表未更動'
