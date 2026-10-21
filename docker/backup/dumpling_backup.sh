#!/bin/sh
# 方案 B v3（2026-10-21）：以官方 Dumpling 匯出 wedding 的「指定快照（TSO）」。在 pingcap/dumpling:v8.5.3 容器內以 sh 執行。
# 用法：
#   docker run --rm --entrypoint sh -v <專案 docker>:/sql:ro pingcap/dumpling:v8.5.3 /sql/backup/dumpling_backup.sh check
#       只檢查：sh 可用、dumpling 程式位置與版本、需要的旗標、CA 憑證檔；不連任何資料庫
#   docker run --rm --entrypoint sh -v <專案 docker>:/sql:ro -v <private\tidb>:/cnf:ro -v <本次資料夾>:/bk pingcap/dumpling:v8.5.3 /sql/backup/dumpling_backup.sh dump
#       需先以 sqldump_backup.sh snapcheck 產生 /bk/snapshot_tso.txt 與 prod_check.txt；以同一 TSO 匯出到 /bk/dump/
# 安全：
#   - 只讀 wedding（--filter wedding.*），--consistency snapshot＋--snapshot 指定 TSO；不使用 flush／lock／none，不修改 GC 或任何設定。
#   - 主機、帳號、密碼從唯讀的 admin.cnf 讀取。Dumpling 只能以 -p 參數接收密碼：密碼只存在於這個暫時容器的程序參數，
#     不出現在使用者的指令、畫面或紀錄檔（本機的 Docker 管理權限者仍可能看到容器程序參數）。
#   - TLS：--ca 指定容器內系統 CA 憑證檔，Dumpling 依主機名稱驗證；找不到 CA 檔即停止，不改成不驗證。
#   - Dumpling 的輸出與日誌只寫入 /bk（dumpling_output.log、dumpling.log，可能含主機或帳號，不要貼出）；畫面只顯示階段與結果。
set -eu
MODE=${1:-}
DV=
for c in /dumpling /usr/local/bin/dumpling /usr/bin/dumpling; do [ -x "$c" ] && { DV=$c; break; }; done
[ -n "$DV" ] || DV=$(command -v dumpling 2>/dev/null || true)
[ -n "$DV" ] || { echo "找不到 dumpling 程式，停止"; exit 4; }
CA=
for c in /etc/ssl/certs/ca-certificates.crt /etc/pki/tls/certs/ca-bundle.crt /etc/ssl/cert.pem /etc/pki/ca-trust/extracted/pem/tls-ca-bundle.pem; do
  [ -s "$c" ] && { CA=$c; break; }
done
FLAGS="consistency snapshot filter filetype threads output ca logfile host port user password"

if [ "$MODE" = check ]; then
  echo "sh：可用"
  echo "dumpling：$DV"
  "$DV" --version 2>&1 | grep -iE 'release version|git commit hash|go version' | head -3 || true
  "$DV" --help > /tmp/h 2>&1 || true
  miss=0
  for fl in $FLAGS; do grep -q -- "--$fl" /tmp/h || { echo "缺少旗標：--$fl"; miss=1; }; done
  [ "$miss" = 0 ] && echo "需要的旗標：都有"
  if [ -n "$CA" ]; then echo "CA 憑證檔：$CA"; else echo "CA 憑證檔：找不到"; miss=1; fi
  [ "$miss" = 0 ] && { echo "檢查通過"; exit 0; } || { echo "檢查未通過，請告知 Claude"; exit 5; }
fi

[ "$MODE" = dump ] || { echo "用法：check 或 dump"; exit 2; }
[ -n "$CA" ] || { echo "找不到 CA 憑證檔，停止（不改成不驗證）"; exit 4; }
[ -s /bk/snapshot_tso.txt ] && [ -s /bk/prod_check.txt ] || { echo "缺少 snapshot_tso.txt 或 prod_check.txt：請先執行 snapcheck"; exit 2; }
for f in dump dumpling_output.log dumpling.log dump_info.txt; do [ -e "/bk/$f" ] && { echo "已存在 $f，未做任何變更"; exit 3; }; done
TSO=$(tr -d ' \r\n' < /bk/snapshot_tso.txt)
case "$TSO" in ''|0*|*[!0-9]*) echo "snapshot_tso.txt 內容不是有效的 TSO，停止"; exit 4;; esac
val() { sed -n "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" /cnf/admin.cnf | head -1 | tr -d '\r' | sed 's/^"\(.*\)"$/\1/; s/^'"'"'\(.*\)'"'"'$/\1/'; }
H=$(val host); P=$(val port); U=$(val user); PW=$(val password)
[ -n "$P" ] || P=4000
[ -n "$H" ] && [ -n "$U" ] && [ -n "$PW" ] || { echo "admin.cnf 缺少主機、帳號或密碼，未做任何變更"; exit 4; }
case "$P" in *[!0-9]*) echo "admin.cnf 連接埠格式異常"; exit 4;; esac
umask 077
T0=$(date -u '+%Y-%m-%d %H:%M:%S UTC')
set +e
"$DV" -h "$H" -P "$P" -u "$U" -p "$PW" --ca "$CA" \
  --consistency snapshot --snapshot "$TSO" --filter 'wedding.*' --filetype sql --threads 1 \
  -o /bk/dump --logfile /bk/dumpling.log > /bk/dumpling_output.log 2>&1
RC=$?
set -e
unset PW
T1=$(date -u '+%Y-%m-%d %H:%M:%S UTC')
if [ "$RC" -ne 0 ]; then
  code=$(grep -oE 'Error [0-9]+|ErrCode[^,]*|\[[A-Z][A-Za-z:]*\]|snapshot|GC life time|safe point' /bk/dumpling_output.log /bk/dumpling.log 2>/dev/null | sed 's/^[^:]*://' | sort -u | head -5 | tr '\n' ' ')
  [ -d /bk/dump ] && mv /bk/dump /bk/dump.failed
  echo "停止：Dumpling 失敗（退出碼 $RC；分類：${code:-未知}；完整訊息在 dumpling_output.log／dumpling.log，不要貼出）"
  exit 6
fi
# 快照證據：metadata 的 Pos 必須等於指定 TSO
POS=$(sed -n 's/^[[:space:]]*Pos:[[:space:]]*//p' /bk/dump/metadata 2>/dev/null | tr -d ' \r' | head -1)
if [ "$POS" != "$TSO" ]; then
  mv /bk/dump /bk/dump.failed
  echo "停止：匯出的快照點（metadata Pos）與指定 TSO 不同，判定失敗"
  exit 7
fi
{
  echo "工具：$("$DV" --version 2>&1 | grep -iE 'release version' | head -1)"
  echo "指定 TSO：$TSO"
  echo "metadata Pos：$POS"
  echo "開始：$T0"
  echo "結束：$T1"
  echo "退出碼：$RC"
  echo "檔案（名稱 大小 SHA-256）："
  for f in /bk/dump/*; do echo "  $(basename "$f") $(wc -c < "$f" | tr -d ' ') $(sha256sum "$f" | cut -d' ' -f1)"; done
} > /bk/dump_info.txt
echo "匯出完成：/bk/dump（$(ls /bk/dump | grep -c '\.sql$') 個 .sql 檔；快照點與指定 TSO 相同；資訊見 dump_info.txt）"
