#!/bin/sh
# 方案 B（2026-10-21）：SQL 連線備援備份。不經 TiDB Cloud 匯出 API，改用一般 SQL 連線（TLS，沿用 admin.cnf）以 mysqldump 匯出 wedding。
# 用法：
#   sh /sql/backup/sqldump_backup.sh dump      在 mysql:8.4 用戶端容器執行（掛載：/cnf＝private\tidb 唯讀、/sql＝專案 docker 唯讀、
#                                              /chk＝核對工具資料夾唯讀〔內含 check_copy.sql〕、/bk＝本次備份資料夾）
#                                              → 正式庫只做查詢：prod_check.txt；mysqldump：wedding_dump.sql、dump_info.txt
#   sh /sql/backup/sqldump_backup.sh restore   在本機隔離（--network none）的 mysql:8.4 伺服器容器執行（掛載 /sql、/chk 唯讀、/bk）
#                                              → 匯入暫時庫 wedding_restoretest → restore_check.txt；之後以 fc.exe 與 prod_check.txt 比對
#   sh /sql/backup/sqldump_backup.sh snapcheck  （方案 B v3）在 mysql:8.4 用戶端容器執行（掛載同 dump）：取一個有效 TSO → snapshot_tso.txt；
#                                              同一連線設定 tidb_snapshot=該 TSO 後執行 check_copy → prod_check.txt（讀的是該快照點的資料）
#   sh /sql/backup/sqldump_backup.sh restore_dump （方案 B v3）在隔離 mysql:8.4 伺服器容器執行：匯入 /bk/dump 的 Dumpling 檔 → restore_check.txt
#   sh /sql/backup/sqldump_backup.sh showerr   顯示 /bk 內錯誤記錄檔（*_error.log），主機、帳號、IP 自動遮罩；只讀，不連資料庫（掛載 /sql、/cnf 唯讀、/bk 唯讀即可）
# /chk 要放「與正式庫目前結構相符」的 check_copy.sql：N1～N3 正式遷移前用 _封存\批次N1-3修改前備份_20261021\docker\real，遷移後用 docker\real。
# 安全：
#   - 正式庫只送查詢與 mysqldump 的一致性讀取交易（--single-transaction），不送全域鎖、不寫入。
#   - admin.cnf 只複製到容器內權限 600 使用，不顯示；TLS 設定照 admin.cnf，不修改。
#   - 完整錯誤只寫入本次資料夾的 *_error.log（可能含主機或帳號，不要貼出）；畫面只顯示階段與錯誤碼。任何錯誤立即停止並回傳非 0。
#   - 匯出失敗時半成品改名為 wedding_dump.sql.failed，不算備份。
set -eu
MODE=${1:-}
umask 077
CHK=/chk/check_copy.sql

if [ "$MODE" = showerr ]; then
  found=0
  # 遮罩用：admin.cnf 裡的主機與帳號（只在容器內讀，不顯示；只用 sed，不依賴 awk）
  H=$(sed -n 's/^[[:space:]]*host[[:space:]]*=[[:space:]]*//p' /cnf/admin.cnf 2>/dev/null | tr -d "\"' \r" | head -1)
  U=$(sed -n 's/^[[:space:]]*user[[:space:]]*=[[:space:]]*//p' /cnf/admin.cnf 2>/dev/null | tr -d "\"' \r" | head -1)
  for f in /bk/*_error.log; do
    [ -e "$f" ] || continue
    found=1
    echo "== $(basename "$f")（已遮罩主機、帳號、IP）"
    HE=$(printf '%s' "$H" | tr -cd 'A-Za-z0-9.-' | sed 's/\./\\./g')
    UE=$(printf '%s' "$U" | tr -cd 'A-Za-z0-9._' | sed 's/\./\\./g')
    sed -E ${HE:+-e "s/$HE/<主機>/g"} ${UE:+-e "s/$UE/<帳號>/g"} \
      -e 's/[A-Za-z0-9.-]+\.tidbcloud\.com/<主機>/g' \
      -e 's/[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+/<IP>/g' \
      -e 's/[A-Za-z0-9]+\.(root|wedding_[a-z]+)/<帳號>/g' \
      -e 's/[Pp]assword[^ ]*/<密碼相關>/g' "$f" | cut -c1-400 | head -20
  done
  [ "$found" = 1 ] || echo "本次資料夾沒有錯誤記錄檔"
  exit 0
fi

[ -r "$CHK" ] || { echo "找不到核對工具 /chk/check_copy.sql，未做任何變更"; exit 2; }

stop() { # $1=階段 $2=錯誤記錄檔
  code=$(grep -o 'ERROR [0-9]*\|Got error: [0-9]*\|mysqldump: [A-Za-z ]*' "$2" 2>/dev/null | tail -1 || true)
  echo "停止：$1 失敗（${code:-未知錯誤}；完整訊息在本次資料夾 $(basename "$2")，不要貼出）"
  exit 6
}

if [ "$MODE" = snapcheck ]; then
  for f in snapshot_tso.txt prod_check.txt snapcheck_error.log dump; do
    [ -e "/bk/$f" ] && { echo "已存在 $f，未做任何變更（請用新的資料夾）"; exit 3; }
  done
  E=/bk/snapcheck_error.log
  cp /cnf/admin.cnf /tmp/a.cnf
  chmod 600 /tmp/a.cnf
  trap 'rm -f /tmp/a.cnf /tmp/s.sql /tmp/out' EXIT
  M="mysql --defaults-extra-file=/tmp/a.cnf --default-character-set=utf8mb4"
  # 1. 取 TSO：交易內先讀一列使交易確實開始，再讀 @@tidb_current_ts，之後結束交易（交易內只有查詢）
  #    TiDB 不接受 START TRANSACTION READ ONLY（未啟用的相容功能，錯誤 1235），故用一般 START TRANSACTION；不開啟 tidb_enable_noop_functions
  $M -N -e "START TRANSACTION; SELECT 1 FROM wedding.weddings LIMIT 1; SELECT 'tso', @@tidb_current_ts; COMMIT;" > /tmp/out 2>>"$E" || stop "取得 TSO" "$E"
  TSO=$(sed -n 's/^tso[[:space:]]*//p' /tmp/out | tr -d ' \r' | tail -1)
  # TSO 是 18～19 位數的十進位整數；不是就停止
  case "$TSO" in ''|0*|*[!0-9]*) echo "停止：取得的 TSO 無效（不是非零整數），未產生核對檔"; exit 7;; esac
  [ ${#TSO} -ge 15 ] || { echo "停止：取得的 TSO 位數異常，未產生核對檔"; exit 7; }
  printf '%s\n' "$TSO" > /bk/snapshot_tso.txt
  echo "已取得快照點 TSO（寫入 snapshot_tso.txt）"
  # 2. 同一個連線：設定 tidb_snapshot → 完整 check_copy → 最後確認 tidb_snapshot 仍為該 TSO
  { echo "SET @@tidb_snapshot = '$TSO';"; cat "$CHK"; echo; echo "SELECT 'snapshot_in_effect', @@tidb_snapshot;"; } > /tmp/s.sql
  $M -B -N wedding < /tmp/s.sql > /tmp/out 2>>"$E" || { rm -f /bk/snapshot_tso.txt; stop "快照點核對查詢（可能是快照已超過保留期限）" "$E"; }
  last=$(tail -1 /tmp/out | tr -d '\r')
  [ "$last" = "$(printf 'snapshot_in_effect\t%s' "$TSO")" ] || { echo "停止：核對時快照設定不符，未產生核對檔"; rm -f /bk/snapshot_tso.txt; exit 7; }
  sed '$d' /tmp/out > /bk/prod_check.txt
  [ -s "$E" ] || rm -f "$E"
  echo "快照點核對結果已寫入 prod_check.txt（$(wc -l < /bk/prod_check.txt) 行）。請立刻執行 Dumpling 匯出（同一資料夾）"
  exit 0
fi

if [ "$MODE" = restore_dump ]; then
  [ -d /bk/dump ] && [ -s /bk/prod_check.txt ] && [ -s /bk/dump_info.txt ] || { echo "找不到 dump 資料夾、prod_check.txt 或 dump_info.txt，請先完成 snapcheck 與 Dumpling 匯出"; exit 2; }
  for f in restore_check.txt restore_error.log file_list.txt; do [ -e "/bk/$f" ] && { echo "已存在 $f，未做任何變更"; exit 3; }; done
  E=/bk/restore_error.log
  # 檔案檢查：只允許建庫檔、各表結構檔、各表資料檔與 metadata；除建庫檔外不得含 USE／CREATE DATABASE
  BAD=0
  : > /tmp/list
  for f in /bk/dump/*; do
    b=$(basename "$f")
    case "$b" in
      metadata|wedding-schema-create.sql) ;;
      wedding.*-schema.sql|wedding.*.[0-9]*.sql)
        grep -qiE '^[[:space:]]*(USE[[:space:]]|CREATE[[:space:]]+(DATABASE|SCHEMA))' "$f" && { echo "異常：$b 含 USE/CREATE DATABASE"; BAD=1; } ;;
      *) echo "異常：未預期的檔案 $b"; BAD=1 ;;
    esac
    echo "$b	$(wc -c < "$f" | tr -d ' ')" >> /tmp/list
  done
  # 每張核對表都要有結構檔；正式庫有資料的表要有資料檔（依 prod_check.txt 筆數）
  for t in $(cut -f1 /bk/prod_check.txt | grep -vxE 'sums|orphans|gallery_relations|gallery_names'); do
    [ -e "/bk/dump/wedding.$t-schema.sql" ] || { echo "缺少結構檔：$t"; BAD=1; }
    pn=$(awk -F'\t' -v t="$t" '$1==t {print $2}' /bk/prod_check.txt)
    n=$(ls /bk/dump 2>/dev/null | grep -cE "^wedding\.$t\.[0-9]+\.sql\$" || true)
    case "$pn" in ''|*[!0-9]*) echo "prod_check.txt 找不到 $t 的筆數"; BAD=1; pn=0;; esac
    [ "$pn" -gt 0 ] && [ "$n" -eq 0 ] && { echo "缺少資料檔：$t（快照點有 $pn 筆）"; BAD=1; }
    echo "$t	資料檔數:$n	快照點筆數:$pn" >> /tmp/list
  done
  cp /tmp/list /bk/file_list.txt
  [ "$BAD" -eq 0 ] || { echo "檔案檢查未通過，未匯入（清單見 file_list.txt）"; exit 5; }
  echo "檔案檢查通過（清單見 file_list.txt）"
  ready=0
  for i in $(seq 1 180); do
    if [ "$(mysql -uroot -N -e 'SELECT @@skip_networking' 2>/dev/null)" = "0" ]; then ready=1; break; fi
    sleep 1
  done
  [ "$ready" = 1 ] || { echo "暫時資料庫未就緒"; exit 1; }
  R="mysql -uroot --default-character-set=utf8mb4"
  $R -e "CREATE DATABASE wedding_restoretest DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci" 2>>"$E" || stop "建立暫時庫" "$E"
  # 全部結構檔與資料檔在同一個連線匯入（外鍵檢查只在此連線暫停，讓結構檔不受建立順序影響）
  { echo "SET FOREIGN_KEY_CHECKS=0;"
    for f in /bk/dump/wedding.*-schema.sql; do cat "$f"; echo; done
    for f in /bk/dump/wedding.*.[0-9]*.sql; do [ -e "$f" ] && { cat "$f"; echo; }; done
    echo "SET FOREIGN_KEY_CHECKS=1;"
  } | $R wedding_restoretest 2>>"$E" || stop "匯入備份" "$E"
  echo "匯入完成"
  $R -B -N wedding_restoretest < "$CHK" > /bk/restore_check.txt 2>>"$E" || stop "還原核對查詢" "$E"
  [ -s "$E" ] || rm -f "$E"
  echo "還原核對結果已寫入 restore_check.txt（$(wc -l < /bk/restore_check.txt) 行）；請用 fc.exe 與 prod_check.txt 比對"
  exit 0
fi

if [ "$MODE" = dump ]; then
  for f in prod_check.txt wedding_dump.sql wedding_dump.sql.failed dump_info.txt dump_error.log; do
    [ -e "/bk/$f" ] && { echo "已存在 $f，未做任何變更"; exit 3; }
  done
  E=/bk/dump_error.log
  cp /cnf/admin.cnf /tmp/a.cnf
  chmod 600 /tmp/a.cnf
  trap 'rm -f /tmp/a.cnf /tmp/h' EXIT
  # 旗標核對：本容器 mysqldump 必須支援以下每一個旗標，否則停止（不改用其他寫法）
  FLAGS="single-transaction quick skip-lock-tables skip-add-locks no-tablespaces set-gtid-purged column-statistics skip-triggers hex-blob result-file"
  mysqldump --help > /tmp/h 2>&1 || true
  for fl in $FLAGS; do
    case "$fl" in skip-*) base=${fl#skip-};; *) base=$fl;; esac
    grep -q -- "--$base" /tmp/h || { echo "此版本 mysqldump 不支援 --$fl，未做任何變更"; exit 4; }
  done
  M="mysql --defaults-extra-file=/tmp/a.cnf --default-character-set=utf8mb4"
  $M -N -e "SELECT 1" > /dev/null 2>>"$E" || stop "連線正式庫" "$E"
  # 1. 正式庫核對（只查詢）
  $M -B -N wedding < "$CHK" > /bk/prod_check.txt 2>>"$E" || stop "正式庫核對查詢" "$E"
  echo "正式庫核對結果已寫入 prod_check.txt（$(wc -l < /bk/prod_check.txt) 行）"
  # 2. mysqldump（只匯出 wedding；不含 USE／CREATE DATABASE；直接寫檔，不經畫面重導向）
  T0=$(date '+%Y-%m-%d %H:%M:%S %z')
  set +e
  mysqldump --defaults-extra-file=/tmp/a.cnf --default-character-set=utf8mb4 \
    --single-transaction --quick --skip-lock-tables --skip-add-locks --no-tablespaces \
    --set-gtid-purged=OFF --column-statistics=0 --skip-triggers --hex-blob \
    --result-file=/bk/wedding_dump.sql wedding 2>>"$E"
  RC=$?
  set -e
  T1=$(date '+%Y-%m-%d %H:%M:%S %z')
  if [ "$RC" -ne 0 ] || ! tail -1 /bk/wedding_dump.sql 2>/dev/null | grep -q '^-- Dump completed'; then
    [ -e /bk/wedding_dump.sql ] && mv /bk/wedding_dump.sql /bk/wedding_dump.sql.failed
    stop "mysqldump（退出碼 $RC）" "$E"
  fi
  {
    echo "工具：$(mysqldump --version)"
    echo "開始：$T0"
    echo "結束：$T1"
    echo "退出碼：$RC"
    echo "檔案大小（位元組）：$(wc -c < /bk/wedding_dump.sql | tr -d ' ')"
    echo "SHA-256：$(sha256sum /bk/wedding_dump.sql | cut -d' ' -f1)"
    echo "表清單：$(grep -o '^CREATE TABLE `[A-Za-z0-9_]*`' /bk/wedding_dump.sql | sed 's/CREATE TABLE //; s/`//g' | tr '\n' ' ')"
    echo "含 USE／CREATE DATABASE：$(grep -ciE '^[[:space:]]*(USE[[:space:]]|CREATE[[:space:]]+(DATABASE|SCHEMA))' /bk/wedding_dump.sql || true) 行"
  } > /bk/dump_info.txt
  [ -s "$E" ] || rm -f "$E"
  echo "匯出完成：wedding_dump.sql（資訊見 dump_info.txt）"
  exit 0
fi

if [ "$MODE" = restore ]; then
  [ -s /bk/wedding_dump.sql ] || { echo "找不到 wedding_dump.sql，請先執行 dump"; exit 2; }
  [ -s /bk/prod_check.txt ] || { echo "找不到 prod_check.txt，請先執行 dump"; exit 2; }
  for f in restore_check.txt restore_error.log; do [ -e "/bk/$f" ] && { echo "已存在 $f，未做任何變更"; exit 3; }; done
  E=/bk/restore_error.log
  # 等待暫時伺服器正式啟動（官方映像初始化期間的暫時伺服器 skip_networking=1，正式伺服器為 0；以 root 無密碼連線，只存在於此隔離容器）
  ready=0
  for i in $(seq 1 180); do
    if [ "$(mysql -uroot -N -e 'SELECT @@skip_networking' 2>/dev/null)" = "0" ]; then ready=1; break; fi
    sleep 1
  done
  [ "$ready" = 1 ] || { echo "暫時資料庫未就緒"; exit 1; }
  R="mysql -uroot --default-character-set=utf8mb4"
  $R -e "CREATE DATABASE wedding_restoretest DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci" 2>>"$E" || stop "建立暫時庫" "$E"
  $R wedding_restoretest < /bk/wedding_dump.sql 2>>"$E" || stop "匯入備份" "$E"
  echo "匯入完成"
  $R -B -N wedding_restoretest < "$CHK" > /bk/restore_check.txt 2>>"$E" || stop "還原核對查詢" "$E"
  [ -s "$E" ] || rm -f "$E"
  echo "還原核對結果已寫入 restore_check.txt（$(wc -l < /bk/restore_check.txt) 行）；請用 fc.exe 與 prod_check.txt 比對"
  exit 0
fi
echo "用法：snapcheck、restore_dump、showerr（方案 B v3）或 dump、restore（已停用的 v1）"; exit 2
