#!/bin/sh
# 階段七：把舊站資料副本匯入 TiDB 新資料庫 wedding，並產生與本機基準相同格式的核對結果。
# 只在 mysql:8.4 容器內執行（掛載：/cnf=private\tidb 唯讀、/demo=private\tidb_demo 唯讀、/sql=專案 docker 唯讀、/real=private\real）。
# 安全：wedding 已存在就停止（不清空、不覆寫）；任何一步錯誤立即停止；外鍵檢查只由匯出檔在本連線 SESSION 暫停；不輸出資料內容或帳號名稱。
set -eu
cp /cnf/admin.cnf /tmp/a.cnf && chmod 600 /tmp/a.cnf
M="mysql --defaults-extra-file=/tmp/a.cnf --default-character-set=utf8mb4"
if $M -N -e "SHOW DATABASES LIKE 'wedding'" | grep -qx wedding; then echo "已存在資料庫 wedding，未做任何變更"; exit 3; fi
APP=$(sed -n 's/^DB_USER=//p' /demo/render_db.env)
case "$APP" in ''|*[!A-Za-z0-9._]*) echo "網站帳號格式異常，未做任何變更"; exit 4;; esac
$M -e "CREATE DATABASE wedding DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci"
echo "建庫完成"
$M wedding < /sql/tidb/01_schema_tidb.sql
echo "結構完成"
$M wedding < /real/wedding_data.sql
echo "資料完成"
$M -e "GRANT SELECT, INSERT, UPDATE, DELETE ON \`wedding\`.* TO '$APP'@'%'"
echo "網站帳號授權完成（wedding 相關授權列數：$($M -N -e "SHOW GRANTS FOR '$APP'@'%'" | grep -c '`wedding`')）"
$M -B -N wedding < /sql/real/check_copy.sql > /real/tidb.txt
echo "核對結果已寫入 tidb.txt（$(wc -l < /real/tidb.txt) 行）"
echo "自動編號檢查（下一號需大於目前最大 id；1＝正常）："
$M -t -e "SELECT t.TABLE_NAME AS tbl, (t.AUTO_INCREMENT > COALESCE(m.mx,0)) AS ok FROM information_schema.TABLES t JOIN (
 SELECT 'budget_items' tn, MAX(id) mx FROM wedding.budget_items UNION ALL SELECT 'gift_records', MAX(id) FROM wedding.gift_records UNION ALL
 SELECT 'groups', MAX(id) FROM wedding.\`groups\` UNION ALL SELECT 'guests', MAX(id) FROM wedding.guests UNION ALL
 SELECT 'push_subscriptions', MAX(id) FROM wedding.push_subscriptions UNION ALL SELECT 'tables_setup', MAX(id) FROM wedding.tables_setup UNION ALL
 SELECT 'users', MAX(id) FROM wedding.users UNION ALL SELECT 'weddings', MAX(id) FROM wedding.weddings UNION ALL SELECT 'whos', MAX(id) FROM wedding.whos
) m ON m.tn = t.TABLE_NAME WHERE t.TABLE_SCHEMA = 'wedding' ORDER BY t.TABLE_NAME"
