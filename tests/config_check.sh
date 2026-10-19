#!/usr/bin/env bash
# 第 1 批設定外部化自動測試：只在 PHP 8.3 測試容器內執行（--network none、專案唯讀掛載）。
# 不連資料庫、不發推播；測試用設定檔與金鑰只在容器暫存目錄，結束即刪除。
# 失敗時只輸出測試名稱、結束碼、固定原因與錯誤分類代碼，不重印原始輸出。
set -u
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
PASS=0; FAIL=0
TESTFP='TestOnly-FingerprintKey-0123456789-abcdefghij'   # 測試用假金鑰，不用於任何網站
FORBID=('S3cr#t' 'PRIVATE KEY' 'Stack trace' 'unclosed-value' "$TESTFP")

# 測試環境自檢：缺擴充屬環境問題，中止且不計為功能失敗
for m in pdo_mysql openssl; do
  php -m | grep -qx "$m" || { echo "測試環境缺少擴充 $m，中止（不視為功能失敗）"; exit 2; }
done

report() { # 名稱 結束碼 原因（空字串表示通過） 分類來源檔
  if [[ -z $3 ]]; then PASS=$((PASS+1)); echo "通過  $1"; return; fi
  FAIL=$((FAIL+1))
  local cats; cats=$(grep -oE '\[[A-Z_]+\]' "$4" 2>/dev/null | sort -u | tr '\n' ' ')
  echo "失敗  $1（exit=$2；$3；分類：${cats:-無}）"
}

judge() { # 預期(ok|fail) 必須字串 結束碼 輸出檔 → 印出原因
  local f
  for f in "${FORBID[@]}"; do grep -qF -- "$f" "$4" && { echo "輸出含禁止內容"; return; }; done
  [[ $1 == ok && $3 -ne 0 ]] && { echo "預期成功但失敗"; return; }
  [[ $1 == fail && $3 -eq 0 ]] && { echo "預期失敗但成功"; return; }
  [[ -n $2 ]] && ! grep -qF -- "$2" "$4" && { echo "缺少預期標記"; return; }
  echo ""
}

pre() { # 名稱 預期 必須字串 環境變數...（部署前預檢）
  local name=$1 expect=$2 must=$3; shift 3
  env -i PATH="$PATH" "$@" php bin/check_config.php --show-source >"$T/out" 2>&1; local code=$?
  report "$name" "$code" "$(judge "$expect" "$must" "$code" "$T/out")" "$T/out"
}

ev() { # 名稱 預期完整輸出 PHP運算式 環境變數...（只載入 env.php，在程序內比對值）
  local name=$1 want=$2 expr=$3; shift 3
  env -i PATH="$PATH" TEST_EXPR="$expr" "$@" \
    php -r 'require "includes/env.php"; echo eval("return " . getenv("TEST_EXPR") . ";");' >"$T/out" 2>"$T/err"
  local code=$? why=""
  [[ $code -ne 0 ]] && why="執行失敗"
  [[ -z $why && "$(cat "$T/out")" != "$want" ]] && why="結果與預期不符"
  report "$name" "$code" "$why" "$T/err"
}

rt() { # 名稱 預期完整輸出 環境變數...（執行期推播行為；SpyPDO 不建立任何連線）
  local name=$1 want=$2; shift 2
  env -i PATH="$PATH" "$@" php -r '
    require "includes/webpush.php";
    final class SpyPDO extends PDO {
      public int $n = 0;
      public function __construct() {}
      public function query(string $q, ?int $m = null, mixed ...$a): PDOStatement|false { $this->n++; throw new RuntimeException("spy"); }
    }
    $db = new SpyPDO();
    wp_notify_seat_needed($db, "測試");
    echo json_encode([wp_push_enabled(), wp_push_public_key(), $db->n]);' >"$T/out" 2>"$T/err"
  local code=$? why=""
  [[ $code -ne 0 ]] && why="執行失敗"
  [[ -z $why && "$(cat "$T/out")" != "$want" ]] && why="結果與預期不符"
  report "$name" "$code" "$why" "$T/err"
}

cat > "$T/ok.env" <<'ENV'
APP_ENV=development
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=file_db
DB_USER=demo
DB_PASS="S3cr#t x\"q"
PUSH_ENABLED=false
ENV
echo "SESSION_FINGERPRINT_KEY=$TESTFP" >> "$T/ok.env"
echo "APP_ORIGIN=http://127.0.0.1:8080" >> "$T/ok.env"
printf '%s' 'S3cr#t x"q' > "$T/expected_pass"
printf 'APP_ENV=development\n=unclosed-value\n' > "$T/bad.env"
printf 'APP_ENV=development\nDB_PASS="unclosed-value\nDB_HOST=127.0.0.1\n' > "$T/unclosed.env"

# 測試用 VAPID 金鑰（一次性，只存在暫存目錄，不用於任何網站）
php -r '
  $mk = function () {
    $k = openssl_pkey_new(["private_key_type" => OPENSSL_KEYTYPE_EC, "curve_name" => "prime256v1"]);
    $d = openssl_pkey_get_details($k)["ec"];
    $raw = "\x04" . str_pad($d["x"], 32, "\0", STR_PAD_LEFT) . str_pad($d["y"], 32, "\0", STR_PAD_LEFT);
    return [$k, rtrim(strtr(base64_encode($raw), "+/", "-_"), "=")];
  };
  [$k, $pub] = $mk(); openssl_pkey_export($k, $pem);
  file_put_contents($argv[1] . "/vapid.pem", $pem);
  file_put_contents($argv[1] . "/vapid.pub", $pub);
  file_put_contents($argv[1] . "/other.pub", $mk()[1]);
' "$T"
PUB=$(cat "$T/vapid.pub"); OTHER=$(cat "$T/other.pub")
F=(WEDDING_ENV_FILE="$T/ok.env")
SYS0=(APP_ENV=production DB_HOST=db.example DB_PORT=4000 DB_NAME=n DB_USER=u DB_PASS=p DB_SSL_CA=/etc/ssl/certs/ca-certificates.crt APP_ORIGIN=https://wedding.example.com)
SYSNR=("${SYS0[@]}" SESSION_FINGERPRINT_KEY="$TESTFP")
SYS=("${SYSNR[@]}" RATE_LIMIT_IP_SOURCE=disabled)
PUSH=(PUSH_ENABLED=true VAPID_SUBJECT=mailto:test@example.com VAPID_PRIVATE_KEY_FILE="$T/vapid.pem")

pre "T01 檔案模式正常"                 ok   "讀值模式：檔案"            "${F[@]}"
pre "T02 無 APP_ENV 也無設定檔"         fail "[CONFIG_MISSING]"
pre "T03 設定檔位於專案內被拒"           fail "[CONFIG_INVALID]"         WEDDING_ENV_FILE=/app/.env.example
ev  "T04 系統值優先於檔案"               'sys_db|系統' 'env_raw("DB_NAME") . "|" . env_source("DB_NAME")' "${F[@]}" DB_NAME=sys_db
pre "T05 系統空字串不被檔案補上"         fail "必要設定為空：DB_NAME"     "${F[@]}" DB_NAME=
pre "T06 系統模式不讀設定檔"             fail "缺少必要設定：DB_HOST"     "${F[@]}" APP_ENV=development
pre "T07 系統模式正式環境正常"           ok   "讀值模式：系統"            "${SYS[@]}"
pre "T08 production 未設 DB_SSL_CA"     fail "DB_SSL_CA"                "${SYS[@]}" DB_SSL_CA=
pre "T09 production＋APP_DEBUG=true"    fail "APP_DEBUG"                "${SYS[@]}" APP_DEBUG=true
pre "T10 DB_PORT 非數字"                fail "DB_PORT"                  "${F[@]}" DB_PORT=abc
pre "T11 APP_ENV 不合法"                fail "APP_ENV"                  "${SYS[@]}" APP_ENV=prod
pre "T12 PUSH_ENABLED=yes"              fail "PUSH_ENABLED"             "${F[@]}" PUSH_ENABLED=yes
pre "T13 PUSH_ENABLED 空字串"            fail "PUSH_ENABLED"             "${F[@]}" PUSH_ENABLED=
ev  "T14 密碼含 # 空白 引號，完整值正確"  'MATCH' 'env_raw("DB_PASS") === file_get_contents(getenv("EXP_FILE")) ? "MATCH" : "MISMATCH"' "${F[@]}" EXP_FILE="$T/expected_pass"
pre "T15 設定檔語法錯誤不洩漏原文"       fail "[DOTENV_PARSE]"           WEDDING_ENV_FILE="$T/bad.env"
pre "T23 未閉合引號：後續設定被略過且安全停止" fail "[CONFIG_MISSING]"   WEDDING_ENV_FILE="$T/unclosed.env"
pre "T16 推播啟用但缺金鑰"               fail "VAPID"                    "${F[@]}" PUSH_ENABLED=true
pre "T17 推播啟用且金鑰配對正確"         ok   "推播：啟用"                "${F[@]}" "${PUSH[@]}" VAPID_PUBLIC_KEY="$PUB"
pre "T18 推播公私鑰不相符"               fail "不相符"                   "${F[@]}" "${PUSH[@]}" VAPID_PUBLIC_KEY="$OTHER"
rt  "T19 推播停用：不查訂閱、不給公鑰"   '[false,"",0]'                  "${F[@]}"
rt  "T20 啟用但設定不完整：執行期不中斷" '[false,"",0]'                  "${F[@]}" PUSH_ENABLED=true
rt  "T21 啟用時查詢失敗：報到不中斷"     "[true,\"$PUB\",1]"             "${F[@]}" "${PUSH[@]}" VAPID_PUBLIC_KEY="$PUB"
pre "T24 缺少 SESSION_FINGERPRINT_KEY"    fail "缺少必要設定：SESSION_FINGERPRINT_KEY" "${SYS0[@]}"
pre "T25 SESSION_FINGERPRINT_KEY 太短"    fail "SESSION_FINGERPRINT_KEY 至少需要 32 個字元" "${SYS0[@]}" SESSION_FINGERPRINT_KEY=short-key-123
pre "T26 APP_ORIGIN 為空"                fail "必要設定為空：APP_ORIGIN" "${SYS[@]}" APP_ORIGIN=
pre "T27 production 的 APP_ORIGIN 用 http" fail "必須是 https"          "${SYS[@]}" APP_ORIGIN=http://wedding.example.com
pre "T28 APP_ORIGIN 含路徑"              fail "APP_ORIGIN 格式"       "${SYS[@]}" APP_ORIGIN=https://wedding.example.com/wedding
pre "T29 production 未設 RATE_LIMIT_IP_SOURCE" fail "缺少必要設定：RATE_LIMIT_IP_SOURCE" "${SYSNR[@]}"
pre "T30 RATE_LIMIT_IP_SOURCE 非法值"     fail "RATE_LIMIT_IP_SOURCE 只能是" "${SYS[@]}" RATE_LIMIT_IP_SOURCE=xff
pre "T31 RATE_LIMIT_IP_SOURCE=cf_connecting_ip 可通過" ok "讀值模式：系統" "${SYS[@]}" RATE_LIMIT_IP_SOURCE=cf_connecting_ip
pre "T22 預檢來源列表不含任何值"         ok   "DB_PASS：檔案"             "${F[@]}"

echo "----"; echo "通過 $PASS 項，失敗 $FAIL 項"
((FAIL == 0))
