#!/bin/sh
# N1～N3 正式庫遷移（2026-10-21）。只在 mysql:8.4 用戶端容器內執行，對正式庫 wedding 套用：
#   sh /sql/migrations/tidb_apply.sh schema     階段一：新增 rsvp_name、rsvp_replied_at 與 guest_logs（掛載 /sql＝專案 docker 唯讀、/cnf＝private\tidb 唯讀）
#   sh /sql/migrations/tidb_apply.sh backfill   階段二：補回覆時間（另掛 /n3＝private\n3 唯讀，內有 replied_backfill.sql）
# 安全：admin.cnf 只複製到容器內 600 使用、不顯示；完整錯誤只寫到容器內暫存檔並只顯示錯誤碼（不留在本機）。
# 結構變更無法 rollback；階段二在一個交易內，筆數不符即整段回復。
set -eu
MODE=${1:-}
cp /cnf/admin.cnf /tmp/a.cnf
chmod 600 /tmp/a.cnf
trap 'rm -f /tmp/a.cnf /tmp/e' EXIT
M="mysql --defaults-extra-file=/tmp/a.cnf --default-character-set=utf8mb4"
fail() { code=$(grep -o 'ERROR [0-9]*' /tmp/e 2>/dev/null | tail -1 || true); echo "停止：$1 失敗（${code:-未知錯誤}）"; exit 6; }
$M -N -e "SELECT 1" > /dev/null 2>/tmp/e || fail "連線正式庫"
HAS=$($M -N -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='wedding' AND table_name='guests' AND column_name IN ('rsvp_name','rsvp_replied_at')" 2>/tmp/e) || fail "檢查欄位"
LOGS=$($M -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='wedding' AND table_name='guest_logs'" 2>/tmp/e) || fail "檢查 guest_logs"
if [ "$MODE" = schema ]; then
  [ "$HAS" = 0 ] && [ "$LOGS" = 0 ] || { echo "wedding 已有部分新結構（新欄位 $HAS 個、guest_logs $LOGS 個），未做任何變更"; exit 3; }
  $M -t wedding < /sql/migrations/20261021_guest_reply_fields_1_schema.sql 2>/tmp/e || fail "階段一（結構）"
  echo "階段一完成"
  exit 0
fi
if [ "$MODE" = backfill ]; then
  [ "$HAS" = 2 ] && [ "$LOGS" = 1 ] || { echo "尚未完成階段一（新欄位 $HAS 個、guest_logs $LOGS 個），未做任何變更"; exit 3; }
  [ -s /n3/replied_backfill.sql ] || { echo "找不到 /n3/replied_backfill.sql，未做任何變更"; exit 2; }
  $M -t wedding < /sql/migrations/20261021_guest_reply_fields_2_backfill.sql 2>/tmp/e || fail "階段二（補值；交易已自動回復）"
  echo "階段二完成"
  exit 0
fi
echo "用法：schema 或 backfill"; exit 2
