#!/bin/sh
# G23: schema only (one new table: cake_extras); production execution is reserved for the human operator.
set -eu
umask 077
MODE=${1:-}
CNF=$(mktemp); ERR=$(mktemp)
trap 'rm -f "$CNF" "$ERR"' EXIT
if [ "$MODE" = tidb ]; then
 cp /cnf/admin.cnf "$CNF"
 M="mysql --defaults-extra-file=$CNF --default-character-set=utf8mb4"
 DB=wedding; SQL=/sql/migrations/20261120_cake_extras_schema.sql
elif [ "$MODE" = local ]; then
 PF=${MARIADB_ROOT_PASSWORD_FILE:-}
 [ -n "$PF" ] && [ -r "$PF" ] || { echo '找不到本機密碼檔，停止'; exit 2; }
 printf '[client]\nuser=root\npassword=%s\n' "$(cat "$PF")" > "$CNF"
 M="mariadb --defaults-extra-file=$CNF --default-character-set=utf8mb4"
 DB=wedding_demo; SQL=$(dirname "$0")/20261120_cake_extras_schema.sql
else echo '用法：local 或 tidb'; exit 2
fi
fail(){ echo "G23 停止：$1，請保留備份並核對狀態"; exit 6; }
CAKES=$($M -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_name IN ('cake_settings','cake_allocations','cake_logs','cake_relation_defaults')" 2>"$ERR") || fail '結構檢查失敗'
[ "$CAKES" = 4 ] || { echo '找不到 G21／G22 的 4 個喜餅資料表，請先完成 G21、G22 遷移'; exit 4; }
HAS=$($M -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_name='cake_extras'" 2>"$ERR") || fail '結構檢查失敗'
[ "$HAS" = 0 ] || { echo '已有 cake_extras，拒絕重複遷移'; exit 3; }
$M "$DB" < "$SQL" 2>"$ERR" || fail '結構遷移未完成'
HAS=$($M -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_name='cake_extras'" 2>"$ERR") || fail '核對失敗'
[ "$HAS" = 1 ] || fail '資料表數不符'
ROWS=$($M -N -e "SELECT COUNT(*) FROM $DB.cake_extras" 2>"$ERR") || fail '核對失敗'
[ "$ROWS" = 0 ] || fail '新表不是空的'
echo 'G23 遷移完成：新增 cake_extras（0 筆），原有資料表與資料未更動'
