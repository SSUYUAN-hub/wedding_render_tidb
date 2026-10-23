#!/bin/sh
# W1 遷移（2026-10-23）：對 weddings 套用 20261023_wedding_info_1_schema.sql。
#   正式庫（mysql:8.4 用戶端容器；掛載 /sql＝專案 docker 唯讀、/cnf＝private\tidb 唯讀）：
#     sh /sql/migrations/w1_apply.sh tidb
#   本機示範庫（先 docker cp 本資料夾到 wedding-demo-db:/tmp/mig）：
#     docker exec wedding-demo-db sh /tmp/mig/w1_apply.sh local
# 已有任一新欄位就停止（不重複執行）；密碼只在容器內使用、不顯示；畫面只顯示結果與錯誤碼。
set -eu
MODE=${1:-}
umask 077
CNF=$(mktemp)
trap 'rm -f "$CNF" /tmp/w1e' EXIT
if [ "$MODE" = tidb ]; then
  cp /cnf/admin.cnf "$CNF"; chmod 600 "$CNF"
  M="mysql --defaults-extra-file=$CNF --default-character-set=utf8mb4"; DB=wedding; SQL=/sql/migrations/20261023_wedding_info_1_schema.sql
elif [ "$MODE" = local ]; then
  PF=${MARIADB_ROOT_PASSWORD_FILE:-}
  [ -n "$PF" ] && [ -r "$PF" ] || { echo "找不到 root 密碼檔設定，未做任何變更"; exit 2; }
  printf '[client]\nuser=root\npassword=%s\n' "$(cat "$PF")" > "$CNF"
  M="mariadb --defaults-extra-file=$CNF --default-character-set=utf8mb4"; DB=wedding_demo; SQL=/tmp/mig/20261023_wedding_info_1_schema.sql
else
  echo "用法：tidb 或 local"; exit 2
fi
fail() { code=$(grep -o 'ERROR [0-9]*' /tmp/w1e 2>/dev/null | tail -1 || true); echo "停止：$1 失敗（${code:-未知錯誤}）"; exit 6; }
$M -N -e "SELECT 1" > /dev/null 2>/tmp/w1e || fail "連線資料庫"
HAS=$($M -N -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='$DB' AND table_name='weddings' AND column_name IN ('venue_county','venue_district','venue_address','venue_phone','maps_url','driving_note')" 2>/tmp/w1e) || fail "檢查欄位"
[ "$HAS" = 0 ] || { echo "$DB 已有部分新欄位（$HAS 個），未做任何變更"; exit 3; }
$M -t "$DB" < "$SQL" 2>/tmp/w1e || fail "W1 遷移"
echo "W1 遷移完成"
