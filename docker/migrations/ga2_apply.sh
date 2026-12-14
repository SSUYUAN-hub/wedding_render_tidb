#!/bin/sh
set -eu
umask 077
CNF=$(mktemp); ERR=$(mktemp)
trap 'rm -f "$CNF" "$ERR"' EXIT
case ${1:-} in
 tidb) cp /cnf/admin.cnf "$CNF"; DB=wedding; CLIENT=mysql; SQL=/sql/migrations/20261212_gallery_jobs.sql;;
 local) PF=${MARIADB_ROOT_PASSWORD_FILE:-}; [ -n "$PF" ] && [ -r "$PF" ] || { echo '缺少本機密碼檔'; exit 2; }; printf '[client]\nuser=root\npassword=%s\n' "$(cat "$PF")" > "$CNF"; DB=wedding_demo; CLIENT=mariadb; SQL=$(dirname "$0")/20261212_gallery_jobs.sql;;
 *) echo '用法：ga2_apply.sh local 或 tidb'; exit 2;;
esac
M="$CLIENT --defaults-extra-file=$CNF --default-character-set=utf8mb4"
HAS=$($M -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_name IN ('gallery_albums','gallery_photos','gallery_members','gallery_album_acl','gallery_download_logs')" 2>"$ERR") || exit 6
[ "$HAS" = 5 ] || { echo '須先完成GA1五表；停止'; exit 3; }
HAS=$($M -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_name='gallery_jobs'" 2>"$ERR") || exit 6
[ "$HAS" = 0 ] || { echo 'gallery_jobs已存在，拒絕重複遷移'; exit 3; }
$M "$DB" < "$SQL" 2>"$ERR" || { echo 'GA2遷移未完成，請依備份核對'; exit 6; }
ROWS=$($M -N "$DB" -e 'SELECT COUNT(*) FROM gallery_jobs' 2>"$ERR") || exit 6
[ "$ROWS" = 0 ] || exit 6
echo 'GA2遷移完成：新增空白gallery_jobs；原有資料未變'
