#!/bin/bash
# 階段七：在本機隔離的 MariaDB 容器（--network none）以舊站結構還原匯出檔，產生核對基準（只有統計與指紋）。
# 只在容器內執行：docker exec wedding-real-base bash /sql/real/local_baseline.sh
# 讀：/sql/demo-db/01_schema.sql（舊站結構）、/real/wedding_data.sql（舊站資料匯出）；寫：/real/baseline.txt。不連外部、不輸出資料內容。
set -euo pipefail
# 等待正式啟動完成（初始化期間的暫時伺服器 port 為 0，正式伺服器為 3306）
ready=0
for i in $(seq 1 120); do
  if [ "$(mariadb -uroot -N -e 'SELECT @@port' 2>/dev/null)" = "3306" ]; then ready=1; break; fi
  sleep 1
done
[ "$ready" = 1 ] || { echo "資料庫未就緒"; exit 1; }
M="mariadb -uroot --default-character-set=utf8mb4"
$M -e "CREATE DATABASE base DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci"
$M base < /sql/demo-db/01_schema.sql
echo "結構完成"
$M base < /real/wedding_data.sql
echo "資料完成"
$M -B -N base < /sql/real/check_copy.sql > /real/baseline.txt
echo "基準已寫入 baseline.txt（$(wc -l < /real/baseline.txt) 行）"
