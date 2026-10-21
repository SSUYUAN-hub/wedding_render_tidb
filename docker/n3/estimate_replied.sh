#!/bin/bash
# N3 補值用：比對兩份快照，找出「上線前已回覆」的賓客分到哪一個時間類別（2026-10-21）。
# 只在本機隔離的 MariaDB 容器（--network none）內執行：docker exec wedding-n3 bash /sql/n3/estimate_replied.sh
# 掛載：/sql＝專案 docker（唯讀）、/real＝private\real（唯讀，舊站匯出 wedding_data.sql，2026-10-19 20:49）、
#       /bk＝private\backup_tidb\20261019_2330（唯讀，P5 備份，2026-10-19 23:27:05）、/n3＝private\n3（寫入輸出檔）。
# 只讀 guests 的 id、rsvp_status、not_in_list 做比對；畫面只顯示筆數，不顯示姓名、電話等內容。
# 輸出 /n3/replied_backfill.sql：只含兩段「依 id 清單補 rsvp_replied_at」的 UPDATE 與筆數核對，供遷移階段二呼叫。
set -euo pipefail
OUT=/n3/replied_backfill.sql
[ -e "$OUT" ] && { echo "已存在 replied_backfill.sql，未做任何變更"; exit 3; }
[ -s /real/wedding_data.sql ] || { echo "找不到舊站匯出 wedding_data.sql"; exit 2; }
GF=$(ls /bk/wedding.guests.*.sql 2>/dev/null || true)
[ -n "$GF" ] || { echo "找不到 P5 備份的 guests 資料檔"; exit 2; }
ready=0
for i in $(seq 1 120); do
  if [ "$(mariadb -uroot -N -e 'SELECT @@port' 2>/dev/null)" = "3306" ]; then ready=1; break; fi
  sleep 1
done
[ "$ready" = 1 ] || { echo "資料庫未就緒"; exit 1; }
M="mariadb -uroot --default-character-set=utf8mb4"
for d in snap1 snap2; do
  $M -e "CREATE DATABASE $d DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci"
  $M $d < /sql/demo-db/01_schema.sql
done
$M snap1 < /real/wedding_data.sql
echo "快照 1（舊站匯出 2026-10-19 20:49）載入完成"
for f in $GF; do ( echo "SET FOREIGN_KEY_CHECKS=0;"; cat "$f" ) | $M snap2; done
echo "快照 2（P5 備份 2026-10-19 23:27:05，只載入 guests）載入完成"

# A：舊站匯出時已非 pending（預建名單）→ 2026-10-19 20:49:00
A=$($M -N -e "SELECT IFNULL(GROUP_CONCAT(id ORDER BY id),'0') FROM snap1.guests WHERE wedding_id=1 AND rsvp_status<>'pending' AND not_in_list=0")
# B：舊站匯出時不是已回覆（pending 或尚未存在）、P5 備份時已非 pending（預建名單）→ 2026-10-19 23:27:05
B=$($M -N -e "SELECT IFNULL(GROUP_CONCAT(g2.id ORDER BY g2.id),'0') FROM snap2.guests g2
  LEFT JOIN snap1.guests g1 ON g1.id=g2.id AND g1.wedding_id=1 AND g1.rsvp_status<>'pending' AND g1.not_in_list=0
  WHERE g2.wedding_id=1 AND g2.rsvp_status<>'pending' AND g2.not_in_list=0 AND g1.id IS NULL")
cnt() { [ "$1" = 0 ] && echo 0 || echo "$1" | tr ',' '\n' | wc -l; }
NA=$(cnt "$A"); NB=$(cnt "$B")
case "$A$B" in *[!0-9,]*) echo "id 清單格式異常，未產生檔案"; exit 4;; esac
echo "統計（只顯示筆數）："
$M -t -e "SELECT '快照1 guests 總筆數' AS 項目, COUNT(*) AS 筆數 FROM snap1.guests
  UNION ALL SELECT '快照1 已回覆（預建）', $NA
  UNION ALL SELECT '快照2 guests 總筆數', COUNT(*) FROM snap2.guests
  UNION ALL SELECT '快照2 不在名單中（由表單新增）', SUM(not_in_list=1) FROM snap2.guests
  UNION ALL SELECT '快照1 之後、快照2 之前回覆（預建）', $NB
  UNION ALL SELECT '快照1 已回覆、快照2 變回 pending（依現況不補）', (SELECT COUNT(*) FROM snap1.guests g1 JOIN snap2.guests g2 ON g2.id=g1.id
       WHERE g1.wedding_id=1 AND g1.rsvp_status<>'pending' AND g1.not_in_list=0 AND g2.rsvp_status='pending')"

umask 077
W="wedding_id=1 AND rsvp_replied_at IS NULL AND rsvp_status<>'pending' AND not_in_list=0"
{
  echo "-- N3 補值（私人檔，由 docker/n3/estimate_replied.sh 產生，$(date '+%Y-%m-%d %H:%M')）。只含 id 清單，不含姓名、電話等內容。"
  echo "-- 由 docker/migrations/20261021_guest_reply_fields_2_backfill.sql 以 source 呼叫，不要單獨執行。"
  echo "-- 第 2a 類：舊站匯出（2026-10-19 20:49）時已回覆，共 $NA 筆；第 2b 類：P5 備份（2026-10-19 23:27:05）時已回覆，共 $NB 筆。"
  echo "SET @e2a = (SELECT COUNT(*) FROM guests WHERE $W AND id IN ($A));"
  echo "UPDATE guests SET rsvp_replied_at='2026-10-19 20:49:00' WHERE $W AND id IN ($A);"
  echo "SET @g2a = ROW_COUNT();"
  echo "SELECT (SELECT 1 FROM (SELECT 1 AS x UNION ALL SELECT 2) t WHERE NOT (@e2a <=> @g2a)) AS \`2a 筆數核對（NULL＝相符）\`;"
  echo "SET @e2b = (SELECT COUNT(*) FROM guests WHERE $W AND id IN ($B));"
  echo "UPDATE guests SET rsvp_replied_at='2026-10-19 23:27:05' WHERE $W AND id IN ($B);"
  echo "SET @g2b = ROW_COUNT();"
  echo "SELECT (SELECT 1 FROM (SELECT 1 AS x UNION ALL SELECT 2) t WHERE NOT (@e2b <=> @g2b)) AS \`2b 筆數核對（NULL＝相符）\`;"
  echo "SET @n2a = $NA, @n2b = $NB;"
} > "$OUT"
echo "已產生 replied_backfill.sql（內容不顯示）"
