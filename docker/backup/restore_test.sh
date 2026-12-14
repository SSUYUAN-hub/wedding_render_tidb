#!/bin/sh
# P5-A 正式備份核對與還原測試。只在 mysql:8.4 容器內執行。
# 掛載：/cnf=private\tidb（唯讀）、/sql=專案 docker（唯讀）、/bk=本次備份資料夾 private\backup_tidb\YYYYMMDD_HHMM
# 用法：
#   sh /sql/backup/restore_test.sh prod     匯出完成後馬上執行：對正式庫 wedding 只做查詢，產生 /bk/prod_check.txt
#   sh /sql/backup/restore_test.sh restore <檔案總數>
#                                           下載完成後執行（需已有 prod_check.txt）：檔案檢查 → 還原到 wedding_restoretest → 產生 /bk/restore_check.txt
#                                           <檔案總數>＝ticloud 下載時顯示的「There are N files」的 N（含建庫檔），不可自行數本機檔案推算
# 安全：
#   - 正式庫只在 prod 模式被查詢（SELECT），沒有任何寫入。
#   - restore 模式：管理連線只建立空的 wedding_restoretest 與臨時帳號；所有備份 SQL 都用臨時帳號執行，
#     臨時帳號只有 wedding_restoretest 的權限（建立後先核對授權並確認讀正式庫會被拒），不改寫任何 SQL 內容。
#   - 臨時帳號密碼只在容器內產生使用，不顯示；結束時（成功或失敗）都刪除本次建立的臨時帳號。
#     wedding_restoretest 保留，刪除另行同意。
#   - mysql 的完整錯誤訊息只寫入本次資料夾的 *_error.log（可能含主機、帳號或資料內容，不要貼出）；
#     畫面只顯示階段與錯誤碼。任何錯誤立即停止並回傳非 0。
set -eu
MODE=${1:-}
TABLES="budget_items gift_records groups guests guest_logs push_subscriptions tables_setup users weddings whos"
CORE="groups users weddings whos"   # 系統運作必有資料的表：一定要有資料檔（guest_logs 可為空，不列入）
# 2026-10-21（N1～N3）加入 guest_logs；核對此日期以前的備份（無 guest_logs 表）請用提交 843f3b3 版本的本檔與 check_copy.sql
cp /cnf/admin.cnf /tmp/a.cnf
chmod 600 /tmp/a.cnf
M="mysql --defaults-extra-file=/tmp/a.cnf --default-character-set=utf8mb4"
umask 077

stop() { # $1=階段 $2=錯誤記錄檔
  code=$(grep -o 'ERROR [0-9]*' "$2" 2>/dev/null | tail -1 || true)
  echo "停止：$1 失敗（${code:-未知錯誤}；完整訊息在本次資料夾 $(basename "$2")，不要貼出）"
  exit 6
}

if [ "$MODE" = prod ]; then
  for f in prod_check.txt prod_error.log; do [ -e "/bk/$f" ] && { echo "已存在 $f，未做任何變更"; exit 3; }; done
  E=/bk/prod_error.log
  $M -B -N wedding < /sql/real/check_copy.sql > /bk/prod_check.txt 2>>"$E" || stop "正式庫核對查詢" "$E"
  [ -s "$E" ] || rm -f "$E"
  echo "正式庫核對結果已寫入 prod_check.txt（$(wc -l < /bk/prod_check.txt) 行）"
  exit 0
fi
[ "$MODE" = restore ] || { echo "用法：prod 或 restore <檔案總數>"; exit 2; }
EXPECT=${2:-}
case "$EXPECT" in ''|*[!0-9]*|0*) echo "缺少或不正確的檔案總數（請填 ticloud 下載時顯示的檔案數，正整數）"; exit 2;; esac
[ -s /bk/prod_check.txt ] || { echo "缺少 prod_check.txt：請先在匯出完成時執行 prod 模式"; exit 2; }
for f in restore_check.txt file_list.txt restore_error.log; do [ -e "/bk/$f" ] && { echo "已存在 $f，未做任何變更"; exit 3; }; done
E=/bk/restore_error.log

# ---- 1. 檔案檢查（只輸出檔名、大小、有無 USE／CREATE DATABASE；不建立任何東西）----
find /bk -type f -name '*.sql' | sort > /tmp/files
[ -s /tmp/files ] || { echo "找不到任何 .sql 備份檔，停止"; exit 4; }
FOUND=$(wc -l < /tmp/files | tr -d ' ')
[ "$FOUND" -eq "$EXPECT" ] || { echo "檔案數不符：官方 $EXPECT 個，資料夾內 $FOUND 個 .sql；未建立任何東西"; exit 5; }
BAD=0
: > /tmp/list
while IFS= read -r f; do
  b=$(basename "$f")
  if grep -qiE '^[[:space:]]*(USE[[:space:]]|CREATE[[:space:]]+(DATABASE|SCHEMA))' "$f"; then h=有; else h=無; fi
  echo "$b	$(wc -c < "$f")	USE/CREATE DATABASE:$h" >> /tmp/list
  case "$b" in
    wedding-schema-create.sql) ;;                                  # 唯一略過的檔
    wedding.*-schema.sql|wedding.*.[0-9]*.sql) [ "$h" = 有 ] && { echo "異常：$b 含 USE/CREATE DATABASE"; BAD=1; } ;;
    *) echo "異常：未預期的檔案 $b"; BAD=1 ;;
  esac
done < /tmp/files
for gallery_table in gallery_albums gallery_photos gallery_members gallery_album_acl gallery_download_logs gallery_jobs; do
  if awk -F '\t' -v t="$gallery_table" '$1==t && $3!="not-installed" {found=1} END{exit !found}' /bk/prod_check.txt; then
    TABLES="$TABLES $gallery_table"
  fi
done
for t in $TABLES; do
  grep -qx ".*/wedding\.$t-schema\.sql" /tmp/files || { echo "缺少結構檔：$t"; BAD=1; }
  # 資料檔數（TiDB Cloud 檔號規則未公開，例如 0000000010000，不檢查序號；完整性以官方檔案總數＋還原後指紋核對）
  i=$(grep -cE "/wedding\.$t\.[0-9]+\.sql\$" /tmp/files || true)
  # 資料檔是否必要：系統必有資料的表一律必要；其他表依 prod_check.txt 的筆數（匯出完成時讀取，非同一瞬間）
  pn=$(awk -F'\t' -v t="$t" '$1==t {print $2}' /bk/prod_check.txt)
  case "$pn" in ''|*[!0-9]*) echo "prod_check.txt 找不到 $t 的筆數"; BAD=1; pn=0;; esac
  need=0; [ "$pn" -gt 0 ] && need=1
  case " $CORE " in *" $t "*) need=1;; esac
  if [ "$need" -eq 1 ] && [ "$i" -eq 0 ]; then echo "缺少資料檔：$t（正式庫有 $pn 筆）"; BAD=1; fi
  if [ "$pn" -eq 0 ] && [ "$i" -gt 0 ]; then echo "注意：$t 正式庫目前 0 筆但備份有資料檔（匯出後被刪除？需人工確認）"; fi
  echo "$t	資料檔數:$i	正式庫筆數:$pn" >> /tmp/list
done
cp /tmp/list /bk/file_list.txt
[ "$BAD" -eq 0 ] || { echo "檔案檢查未通過，未建立任何東西（清單見 file_list.txt）"; exit 5; }
echo "檔案檢查通過（清單見 file_list.txt）"

# ---- 2. 建立空測試庫與臨時帳號（管理連線）----
EXIST=$($M -N -e "SHOW DATABASES LIKE 'wedding_restoretest'" 2>>"$E") || stop "檢查測試庫是否存在" "$E"
[ "$EXIST" = wedding_restoretest ] && { echo "已存在 wedding_restoretest，未做任何變更"; exit 3; }
ADMIN_USER=$(sed -n 's/^[[:space:]]*user[[:space:]]*=[[:space:]]*//p' /tmp/a.cnf | tr -d "\"' \r")
case "$ADMIN_USER" in *.*) ;; *) echo "管理帳號格式異常，未做任何變更"; exit 4;; esac
RU="${ADMIN_USER%%.*}.wedding_restore"
case "$RU" in *[!A-Za-z0-9._]*) echo "帳號格式異常，未做任何變更"; exit 4;; esac
RP=$(head -c 64 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | cut -c1-32)
[ ${#RP} -eq 32 ] || { echo "密碼產生失敗"; exit 4; }
CREATED=0
cleanup() {
  if [ "$CREATED" -eq 1 ]; then
    if $M -e "DROP USER IF EXISTS '$RU'@'%'" 2>>"$E"; then echo "臨時帳號已刪除"; else echo "警告：臨時帳號刪除失敗，請告知 Claude（錯誤在 restore_error.log）"; fi
  fi
  rm -f /tmp/r.cnf
}
trap cleanup EXIT
$M -e "CREATE DATABASE wedding_restoretest DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci" 2>>"$E" || stop "建立 wedding_restoretest" "$E"
echo "已建立空的 wedding_restoretest"
printf "CREATE USER '%s'@'%%' IDENTIFIED BY '%s';\n" "$RU" "$RP" | $M 2>>"$E" || stop "建立臨時帳號（可能已存在同名帳號，未刪除任何帳號）" "$E"
CREATED=1
$M -e "GRANT SELECT, INSERT, CREATE, ALTER, INDEX, REFERENCES ON \`wedding_restoretest\`.* TO '$RU'@'%'" 2>>"$E" || stop "授權臨時帳號" "$E"
# 授權核對：只允許 USAGE ON *.* 與 wedding_restoretest 這兩種，其餘（角色、其他庫、全域權限）一律停止
$M -N -e "SHOW GRANTS FOR '$RU'@'%'" > /tmp/g 2>>"$E" || stop "讀取臨時帳號授權" "$E"
BADG=$(grep -cvE "^GRANT USAGE ON \*\.\* TO |^GRANT [A-Z, ]+ ON \`wedding_restoretest\`\.\* TO " /tmp/g || true)
OKG=$(grep -cE "ON \`wedding_restoretest\`\.\* TO " /tmp/g || true)
[ "$BADG" -eq 0 ] && [ "$OKG" -eq 1 ] || { echo "停止：臨時帳號授權不符預期（共 $(wc -l < /tmp/g) 行、異常 $BADG 行），未匯入任何資料"; exit 7; }
echo "臨時帳號授權核對通過（只有 wedding_restoretest）"
grep -viE '^[[:space:]]*(user|password)[[:space:]]*=' /tmp/a.cnf > /tmp/r.cnf
printf "user=%s\npassword=%s\n" "$RU" "$RP" >> /tmp/r.cnf
chmod 600 /tmp/r.cnf
R="mysql --defaults-extra-file=/tmp/r.cnf --default-character-set=utf8mb4"
# 實測：臨時帳號讀正式庫必須被拒（只送 SELECT，不送任何寫入）
if $R -N -e "SELECT 1 FROM wedding.users LIMIT 1" > /dev/null 2>/tmp/deny; then
  echo "停止：臨時帳號竟可讀正式庫，未匯入任何資料"; exit 7
fi
grep -qE 'ERROR (1142|1044)' /tmp/deny || { cat /tmp/deny >> "$E"; stop "確認正式庫存取被拒（錯誤不是權限拒絕）" "$E"; }
echo "已確認臨時帳號無法存取正式庫"

# ---- 3. 用臨時帳號還原（遇錯即停）----
grep -- '-schema\.sql$' /tmp/files | grep -v '/wedding-schema-create\.sql$' > /tmp/sf
while IFS= read -r f; do $R wedding_restoretest < "$f" 2>>"$E" || stop "結構還原（$(basename "$f")）" "$E"; done < /tmp/sf
echo "結構還原完成"
grep -E '/wedding\.[A-Za-z0-9_]+\.[0-9]+\.sql$' /tmp/files > /tmp/df || true
while IFS= read -r f; do $R wedding_restoretest < "$f" 2>>"$E" || stop "資料還原（$(basename "$f")）" "$E"; done < /tmp/df
echo "資料還原完成"

# ---- 4. 核對 ----
$R -B -N wedding_restoretest < /sql/real/check_copy.sql > /bk/restore_check.txt 2>>"$E" || stop "還原核對查詢" "$E"
[ -s "$E" ] || rm -f "$E"
echo "還原核對結果已寫入 restore_check.txt（$(wc -l < /bk/restore_check.txt) 行）；請用 fc 與 prod_check.txt 比對"
