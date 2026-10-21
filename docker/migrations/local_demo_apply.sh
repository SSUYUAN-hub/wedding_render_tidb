#!/bin/bash
# 只供本機示範庫（wedding-demo-db 容器，資料庫 wedding_demo，假資料）套用 N1～N3 遷移階段一＋二。
# 用法（使用者在本機執行，先把本資料夾複製進容器）：
#   docker cp D:\系統專案\wedding_render_tidb\docker\migrations wedding-demo-db:/tmp/mig
#   docker exec wedding-demo-db bash /tmp/mig/local_demo_apply.sh
# root 密碼由容器原本掛載的 MARIADB_ROOT_PASSWORD_FILE 讀取，寫入容器內權限 600 的暫存設定檔，不顯示、結束即刪除。
# 示範庫沒有正式快照，階段二的快照分類（②）以空清單代替，只會套用 ①（不在名單中→建立時間）與 ③（截止時間）。
set -euo pipefail
DB=wedding_demo
PF=${MARIADB_ROOT_PASSWORD_FILE:-}
[ -n "$PF" ] && [ -r "$PF" ] || { echo "找不到 root 密碼檔設定，未做任何變更"; exit 2; }
umask 077
CNF=$(mktemp)
trap 'rm -f "$CNF"; rm -rf /n3' EXIT
printf '[client]\nuser=root\npassword=%s\n' "$(cat "$PF")" > "$CNF"
M="mariadb --defaults-extra-file=$CNF --default-character-set=utf8mb4"
$M -N -e "SELECT 1" >/dev/null 2>&1 || { echo "root 連線失敗，未做任何變更"; exit 4; }
HAS=$($M -N -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='$DB' AND table_name='guests' AND column_name IN ('rsvp_name','rsvp_replied_at')")
[ "$HAS" = 0 ] || { echo "$DB 已有新欄位（$HAS 個），未做任何變更"; exit 3; }
echo "== 階段一（結構）"
$M $DB < /tmp/mig/20261021_guest_reply_fields_1_schema.sql
mkdir -p /n3
printf "SET @e2a=0, @g2a=0, @e2b=0, @g2b=0, @n2a=0, @n2b=0;\n" > /n3/replied_backfill.sql
echo "== 階段二（補值）"
$M $DB < /tmp/mig/20261021_guest_reply_fields_2_backfill.sql
echo "完成"
