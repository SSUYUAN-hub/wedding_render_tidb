# 婚禮系統壓力測試一鍵腳本（P1，2026-11-06 使用者同意；P1 v4 補強 A～D 2026-11-06）
# 用法（PowerShell，在專案資料夾）：
#   powershell -ExecutionPolicy Bypass -File docker\loadtest\run_loadtest.ps1          （單人跑通→登入尖峰→8 人主驗收→16 人餘裕→重複報到／同時報到／查錯限速）
#   ... run_loadtest.ps1 -Probe                                                          （另加 32、64 人探上限）
# 做法：另建隔離的壓測網站（與目前本機測試站同一個映像，限制 0.5 CPU／512 MB，比照 Render Starter）
#       ＋隔離資料庫（MariaDB，記憶體內、只有合成資料）；兩者只在專用內部網路，沒有對外連接埠。
#       每次執行的容器、網路都帶本次時間戳記名稱與標籤 wedding-loadtest=<時間>，只清除本次建立的東西。
# 不碰：目前本機測試站 wedding-app、示範資料庫 wedding-demo-db、正式站、正式 TiDB；不讀 private 資料夾；不送推播。
# 結束後（成功或失敗）一律刪除本次建立的容器、網路、背景工作與暫存檔（含隨機密碼）。報告存到 wedding_scan\loadtest\<時間>\。
# 結束碼：0＝全部通過；1＝準備階段失敗（沒有開始壓測）；3＝有情境未通過門檻或資料核對不符。
param([switch]$Probe)
$ErrorActionPreference = 'Continue'

$repo   = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$stamp  = Get-Date -Format 'yyyyMMdd_HHmmss'
$report = Join-Path (Join-Path (Split-Path $repo -Parent) 'wedding_scan\loadtest') $stamp
$tmpRoot = [System.IO.Path]::GetFullPath([System.IO.Path]::GetTempPath())
$tmp    = Join-Path $tmpRoot "wedding_lt_$stamp"
$sfx    = $stamp -replace '_', ''
$net = "lt-net-$sfx"; $web = "lt-web-$sfx"; $dbc = "lt-db-$sfx"      # 容器名稱每次不同；網站內仍用別名 lt-web／lt-db
$LABEL = "wedding-loadtest=$sfx"
$K6IMG = 'grafana/k6:0.54.0'; $DBIMG = 'mariadb:11.4.13'
$TARGET = 'http://lt-web:8080'
$MIN = @{ checkin = 50; assign = 10; gift = 5 }                        # 主驗收／餘裕／探上限的最少成功筆數
$oldEnc = [Console]::OutputEncoding
[Console]::OutputEncoding = New-Object System.Text.UTF8Encoding($false) # k6 輸出是 UTF-8，避免中文亂碼

function Say([string]$m) { Write-Host $m }
function Bad([string]$m) { Write-Host $m -ForegroundColor Red }
function Exists([string]$kind, [string]$n) { docker $kind inspect $n *> $null; return ($LASTEXITCODE -eq 0) }
function RandHex([int]$bytes) {
    $b = New-Object byte[] $bytes
    [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b)
    return (($b | ForEach-Object { $_.ToString('x2') }) -join '')
}
function Utf8NoBom([string]$path, [string]$text) { [System.IO.File]::WriteAllText($path, $text, (New-Object System.Text.UTF8Encoding($false))) }
# SQL 由標準輸入送進容器；密碼取自容器內環境變數（十六進位、無空白），不出現在指令列。回傳每一列（欄位以 Tab 分隔）
function Db-Lines([string]$sql) {
    $out = @($sql | docker exec -i $dbc sh -c 'exec mariadb -uroot -p$MARIADB_ROOT_PASSWORD -N -B wedding_lt' 2>$null)
    return @($out | ForEach-Object { "$_".Trim() } | Where-Object { $_ -ne '' })
}
function Db-Query([string]$sql) { return ((Db-Lines $sql) -join ' ').Trim() }
# 逐筆比對：測試記錄的集合與資料庫的集合必須完全相同
function Compare-Set([string]$name, [string[]]$want, [string[]]$have) {
    $w = @($want | Sort-Object); $h = @($have | Sort-Object)
    $dup = @($w | Group-Object | Where-Object { $_.Count -gt 1 } | ForEach-Object { $_.Name })
    $miss = @($w | Sort-Object -Unique | Where-Object { $h -notcontains $_ })
    $extra = @($h | Where-Object { $w -notcontains $_ })
    $ok = ($dup.Count -eq 0) -and ($miss.Count -eq 0) -and ($extra.Count -eq 0)
    $txt = "$name $($w.Count)/$($h.Count)"
    if (-not $ok) {
        $txt += '（'
        if ($miss.Count) { $txt += "資料庫缺 $($miss.Count) 筆，例：$(($miss | Select-Object -First 3) -join '、')；" }
        if ($extra.Count) { $txt += "資料庫多 $($extra.Count) 筆，例：$(($extra | Select-Object -First 3) -join '、')；" }
        if ($dup.Count) { $txt += "同一筆被記為成功兩次 $($dup.Count) 筆，例：$(($dup | Select-Object -First 3) -join '、')；" }
        $txt = $txt.TrimEnd('；') + '）'
    }
    return @{ ok = $ok; txt = $txt; n = $w.Count }
}

$jobs = New-Object System.Collections.ArrayList
$created = $false
try {
    # ---------- 準備 ----------
    Say '[準備 1/6] 檢查 Docker 與映像'
    docker version *> $null
    if ($LASTEXITCODE -ne 0) { Bad 'Docker 沒有在執行，請先開啟 Docker Desktop。'; exit 1 }
    $left = @(docker ps -aq --filter 'label=wedding-loadtest' 2>$null)
    if ($left.Count -gt 0) { Write-Host "提醒：有 $($left.Count) 個以前壓測留下的容器（本次不會動它們）。要清除請執行：docker ps -aq --filter label=wedding-loadtest | ForEach-Object { docker rm -f `$_ }" -ForegroundColor Yellow }
    $siteImage = "$(docker inspect -f '{{.Image}}' wedding-app 2>$null)".Trim()
    if ($siteImage -eq '') { Bad '找不到目前的本機測試站 wedding-app，無法取得同版網站映像。'; exit 1 }
    foreach ($img in @($K6IMG, $DBIMG)) {
        if (-not (Exists 'image' $img)) { docker pull $img; if ($LASTEXITCODE -ne 0) { Bad "下載 $img 失敗。"; exit 1 } }
    }

    Say '[準備 2/6] 建立暫存檔（隨機密碼只存在本次測試）'
    if (Test-Path -LiteralPath $tmp) { Bad "暫存資料夾 $tmp 已存在，停止。"; exit 1 }
    New-Item -ItemType Directory -Path $tmp, (Join-Path $tmp 'k6'), (Join-Path $tmp 'data'), $report -Force | Out-Null
    $rootPw = RandHex 24; $appPw = RandHex 24; $staffPw = 'Lt-' + (RandHex 16); $fp = RandHex 32
    $schemaSrc = Join-Path $repo 'docker\tidb\01_schema_tidb.sql'
    foreach ($f in @($schemaSrc, (Join-Path $PSScriptRoot 'k6_wedding.js'), (Join-Path $PSScriptRoot 'seed.php'))) {
        if (-not (Test-Path -LiteralPath $f)) { Bad "找不到 $f，停止。"; exit 1 }
    }
    # 結構沿用正式庫建立用的 01_schema_tidb.sql，只拿掉 TiDB 專用的 AUTO_ID_CACHE 選項（MariaDB 不支援）
    $schema = (Get-Content -LiteralPath $schemaSrc -Raw -Encoding UTF8) -replace ' AUTO_ID_CACHE=1', ''
    Utf8NoBom (Join-Path $tmp 'schema.sql') $schema
    Utf8NoBom (Join-Path $tmp 'db.env') "MARIADB_ROOT_PASSWORD=$rootPw`nMARIADB_DATABASE=wedding_lt`nMARIADB_USER=lt_app`nMARIADB_PASSWORD=$appPw`n"
    Utf8NoBom (Join-Path $tmp 'web.env') ("APP_ENV=testing`nAPP_DEBUG=false`nDB_HOST=lt-db`nDB_PORT=3306`nDB_NAME=wedding_lt`nDB_USER=lt_app`nDB_PASS=$appPw`n" +
        "SESSION_FINGERPRINT_KEY=$fp`nAPP_ORIGIN=$TARGET`nRATE_LIMIT_IP_SOURCE=remote_addr`nPUSH_ENABLED=false`nSESSION_COOKIE_SECURE=0`n")
    Utf8NoBom (Join-Path $tmp 'k6.env') "LT_TARGET=$TARGET`nLT_PASS=$staffPw`nK6_NO_USAGE_REPORT=true`n"
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'k6_wedding.js') -Destination (Join-Path $tmp 'k6\k6_wedding.js')

    Say "[準備 3/6] 建立隔離網路與資料庫（記憶體內、無對外連接埠；本次代號 $sfx）"
    $created = $true
    docker network create --internal --label $LABEL $net | Out-Null
    if ($LASTEXITCODE -ne 0) { Bad '建立內部網路失敗。'; exit 1 }
    docker run -d --name $dbc --label $LABEL --network $net --network-alias lt-db --tmpfs /var/lib/mysql --env-file (Join-Path $tmp 'db.env') `
        -v "$(Join-Path $tmp 'schema.sql'):/docker-entrypoint-initdb.d/01_schema.sql:ro" $DBIMG `
        --character-set-server=utf8mb4 --collation-server=utf8mb4_general_ci | Out-Null
    if ($LASTEXITCODE -ne 0) { Bad '隔離資料庫啟動失敗。'; exit 1 }
    $ok = $false; $tables = ''
    for ($i = 0; $i -lt 60; $i++) {
        docker exec $dbc healthcheck.sh --connect --innodb_initialized *> $null
        if ($LASTEXITCODE -eq 0) {
            $tables = Db-Query 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()'
            if ($tables -eq '15') { $ok = $true; break }   # 01_schema_tidb.sql 共 15 張表（G22 加 cake_relation_defaults、G23 加 cake_extras）
        }
        Start-Sleep -Seconds 2
    }
    if (-not $ok) {
        Bad "隔離資料庫一直沒有就緒或結構沒有建好（目前資料表數：'$tables'，應為 15）。以下是資料庫最後幾行訊息："
        docker logs --tail 15 $dbc 2>&1 | ForEach-Object { "  $_" }
        exit 1
    }

    Say '[準備 4/6] 啟動壓測網站（同版映像，0.5 CPU／512 MB）'
    docker run -d --name $web --label $LABEL --network $net --network-alias lt-web --cpus 0.5 --memory 512m --memory-swap 512m `
        --env-file (Join-Path $tmp 'web.env') $siteImage | Out-Null
    if ($LASTEXITCODE -ne 0) { Bad '壓測網站啟動失敗。'; exit 1 }
    $ok = $false
    for ($i = 0; $i -lt 30; $i++) {
        $h = docker exec $web php -r "echo @file_get_contents('http://127.0.0.1:8080/wedding/healthz.php?db=1');" 2>$null
        if ("$h" -match '"db"\s*:\s*true') { $ok = $true; break }
        Start-Sleep -Seconds 2
    }
    if (-not $ok) { Bad '壓測網站健康檢查沒有通過。'; docker logs --tail 20 $web; exit 1 }

    Say '[準備 5/6] 安全核對：只打隔離環境'
    $ident = "$(docker exec $web sh -c 'echo $DB_HOST $DB_NAME $APP_ORIGIN')".Trim()
    $internal = "$(docker network inspect -f '{{.Internal}}' $net)".Trim()
    $ports = "$(docker port $web)".Trim()
    if ($ident -ne "lt-db wedding_lt $TARGET" -or $internal -ne 'true' -or $ports -ne '') { Bad "安全核對不符（$ident／內部網路 $internal／對外埠 $ports），停止。"; exit 1 }

    Say '[準備 6/6] 完成，開始壓測'
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'seed.php') -Destination (Join-Path $tmp 'seed.php')
    docker cp (Join-Path $tmp 'seed.php') "${web}:/tmp/lt_seed.php" | Out-Null

    # ---------- 壓測 ----------
    $modes = @('smoke', 'login', 'main', 'margin')
    if ($Probe) { $modes += @('probe32', 'probe64') }
    $modes += 'edge'                     # 查錯限速會留下暫停紀錄，所以放最後
    $pressure = @('main', 'margin', 'probe32', 'probe64')
    $results = @(); $allPass = $true; $stopPressure = $false
    foreach ($mode in $modes) {
        if ($stopPressure -and $mode -in @('margin', 'probe32', 'probe64')) { $results += "$mode：略過（前一階段未通過，不再加壓）"; continue }
        Write-Host ''
        Write-Host "===== 情境 $mode =====" -ForegroundColor Cyan
        docker exec $web rm -rf /tmp/wedding-ratelimit *> $null
        docker exec -e "LT_PASS=$staffPw" $web php /tmp/lt_seed.php
        if ($LASTEXITCODE -ne 0) { Bad '合成資料建立失敗，停止。'; $allPass = $false; break }
        docker cp "${web}:/tmp/lt_data.json" (Join-Path $tmp 'data\lt_data.json') | Out-Null

        $statFile = Join-Path $tmp "stats_$mode.txt"; $stopFlag = Join-Path $tmp "stop_$mode"
        $recFile = Join-Path $report "records_$mode.txt"
        $sampler = Start-Job -ArgumentList $web, $statFile, $stopFlag -ScriptBlock {
            param($c, $f, $s)
            while (-not (Test-Path -LiteralPath $s)) {
                docker stats --no-stream --format '{{.CPUPerc}},{{.MemUsage}}' $c 2>$null | Add-Content -LiteralPath $f
                Start-Sleep -Seconds 1
            }
        }
        [void]$jobs.Add($sampler)
        # 公開報到查詢用另一個 k6 同時跑（各自的虛擬使用者編號互不影響）；報告檔名依所屬情境，不互相覆蓋
        $pubMode = @{ main = 'pub30_5m'; margin = 'pub60_3m'; probe32 = 'pub60_2m'; probe64 = 'pub60_2m' }[$mode]
        $pubTag = "pub_$mode"
        $pubJob = $null
        if ($pubMode) {
            $pubJob = Start-Job -ArgumentList $net, (Join-Path $tmp 'k6.env'), $pubMode, $pubTag, (Join-Path $tmp 'k6'), (Join-Path $tmp 'data'), $report, $K6IMG, "lt-k6pub-$mode-$sfx", $LABEL -ScriptBlock {
                param($n, $envf, $pm, $tag, $k6dir, $data, $out, $img, $name, $label)
                [Console]::OutputEncoding = New-Object System.Text.UTF8Encoding($false)
                docker run --rm --name $name --label $label --network $n --env-file $envf -e "MODE=$pm" -e "REPORT_TAG=$tag" -v "${k6dir}:/scripts:ro" -v "${data}:/data:ro" -v "${out}:/out" $img run -q --no-color /scripts/k6_wedding.js 2>&1 | ForEach-Object { "$_" }
                "PUBRC=$LASTEXITCODE"
            }
            [void]$jobs.Add($pubJob)
        }
        # 工作人員情境：畫面照常顯示；每筆成功寫入（REC|…）另存成逐筆記錄檔
        $recs = New-Object System.Collections.ArrayList
        docker run --rm --name "lt-k6-$mode-$sfx" --label $LABEL --network $net --env-file (Join-Path $tmp 'k6.env') -e "MODE=$mode" `
            -v "$(Join-Path $tmp 'k6'):/scripts:ro" -v "$(Join-Path $tmp 'data'):/data:ro" -v "${report}:/out" `
            $K6IMG run -q --no-color /scripts/k6_wedding.js 2>&1 | ForEach-Object {
                $s = "$_"
                if ($s -match 'msg="REC\|([^"]+)"') { [void]$recs.Add($matches[1]) } else { Write-Host $s }
            }
        $k6rc = $LASTEXITCODE
        Utf8NoBom $recFile (($recs -join "`r`n") + "`r`n")
        $pubNote = ''
        if ($pubJob) {
            Wait-Job $pubJob -Timeout 420 | Out-Null
            if ($pubJob.State -eq 'Running') { Stop-Job $pubJob; docker rm -f "lt-k6pub-$mode-$sfx" *> $null; Bad '公開查詢逾時，已強制停止。' }
            $pubOut = @(Receive-Job $pubJob); Remove-Job $pubJob -Force | Out-Null; $jobs.Remove($pubJob)
            Write-Host "--- 同時進行的公開報到查詢（$pubMode）---"
            $pubOut | Where-Object { "$_" -notmatch '^PUBRC=' } | ForEach-Object { Write-Host "$_" }
            $pubRc = (($pubOut | Where-Object { "$_" -match '^PUBRC=' }) -replace 'PUBRC=', '') | Select-Object -Last 1
            if ("$pubRc" -ne '0') { if ($k6rc -eq 0) { $k6rc = 98 }; Write-Host "公開查詢未通過（結束碼 $pubRc）" -ForegroundColor Yellow }
            $pubCountFile = Join-Path $report "counts_$pubTag.json"
            if (Test-Path -LiteralPath $pubCountFile) {
                $pc = Get-Content -LiteralPath $pubCountFile -Raw -Encoding UTF8 | ConvertFrom-Json
                $pubNote = "；公開查詢完成 $($pc.iterations) 次、略過 $($pc.dropped) 次、應用失敗 $($pc.app_fail)"
            } else { $pubNote = '；公開查詢沒有產生結果檔'; if ($k6rc -eq 0) { $k6rc = 98 } }
        }
        New-Item -ItemType File -Path $stopFlag -Force | Out-Null
        Wait-Job $sampler -Timeout 15 | Out-Null
        if ($sampler.State -eq 'Running') { Stop-Job $sampler }
        Remove-Job $sampler -Force | Out-Null; $jobs.Remove($sampler)

        $cpuMax = 0.0; $memMax = 0.0; $samples = 0
        if (Test-Path -LiteralPath $statFile) {
            foreach ($line in Get-Content -LiteralPath $statFile) {
                $p = $line -split ','
                if ($p.Count -ge 2 -and $p[0] -match '[0-9]') {
                    $samples++
                    $c = [double](($p[0] -replace '%', '').Trim()); if ($c -gt $cpuMax) { $cpuMax = $c }
                    $m = ($p[1] -split '/')[0].Trim()
                    $v = [double]($m -replace '[^0-9.]', ''); if ($m -match 'GiB') { $v *= 1024 } elseif ($m -match 'KiB') { $v /= 1024 }
                    if ($v -gt $memMax) { $memMax = $v }
                }
            }
        }
        if ($samples -gt 0) { $res = "CPU 高峰 {0:N0}%（上限 50%）、記憶體高峰 {1:N0} MiB／512（取樣 {2} 次）" -f $cpuMax, $memMax, $samples }
        else { $res = 'CPU／記憶體：未取樣' }
        $state = "$(docker inspect -f '{{.State.Running}} {{.State.OOMKilled}} {{.RestartCount}}' $web 2>$null)".Trim()

        # 資料核對：逐筆比對測試記錄的成功寫入與資料庫實際資料
        $dataOk = $true; $dataNote = ''
        $countFile = Join-Path $report "counts_$mode.json"
        if (Test-Path -LiteralPath $countFile) {
            $cnt = Get-Content -LiteralPath $countFile -Raw -Encoding UTF8 | ConvertFrom-Json
            $wantC = @($recs | Where-Object { $_ -like 'checkin|*' } | ForEach-Object { ($_ -split '\|')[1] })
            $wantA = @($recs | Where-Object { $_ -like 'assign|*' } | ForEach-Object { $p = $_ -split '\|'; "$($p[1])→$($p[2])" })
            $wantG = @($recs | Where-Object { $_ -like 'gift|*' } | ForEach-Object { $p = $_ -split '\|'; "$($p[1])/$($p[2])/$($p[3])" })
            $haveC = Db-Lines 'SELECT id FROM guests WHERE checked_in=1'
            $haveA = @(Db-Lines 'SELECT id, table_id FROM guests WHERE table_id IS NOT NULL' | ForEach-Object { $p = $_ -split "`t"; "$($p[0])→$($p[1])" })
            $haveG = @(Db-Lines 'SELECT guest_id, amount, method FROM gift_records' | ForEach-Object { $p = $_ -split "`t"; "$($p[0])/$($p[1])/$($p[2])" })
            $rc = Compare-Set '報到' $wantC $haveC
            $ra = Compare-Set '排座位' $wantA $haveA
            $rg = Compare-Set '禮金' $wantG $haveG
            $dataOk = $rc.ok -and $ra.ok -and $rg.ok
            $sumOk = ($rc.n -eq [int]$cnt.checkin_ok) -and ($ra.n -eq [int]$cnt.assign_ok) -and ($rg.n -eq [int]$cnt.gift_ok)
            if (-not $sumOk) { $dataOk = $false }
            $dataNote = "逐筆核對 $($rc.txt)、$($ra.txt)（座位不足 $($cnt.seat_full)）、$($rg.txt)（測試記錄/資料庫）"
            if (-not $sumOk) { $dataNote += "；逐筆記錄數與 k6 計數不一致（報到 $($cnt.checkin_ok)、排座位 $($cnt.assign_ok)、禮金 $($cnt.gift_ok)）" }
            if ($mode -in $pressure) {
                $low = @()
                if ($rc.n -lt $MIN.checkin) { $low += "報到 $($rc.n)<$($MIN.checkin)" }
                if ($ra.n -lt $MIN.assign) { $low += "排座位 $($ra.n)<$($MIN.assign)" }
                if ($rg.n -lt $MIN.gift) { $low += "禮金 $($rg.n)<$($MIN.gift)" }
                if ($low.Count) { $dataOk = $false; $dataNote += "；成功筆數太少，結果不足以判斷（$($low -join '、')）" }
            }
            $dataNote += "；應用失敗 $($cnt.app_fail)、5xx $($cnt.http_5xx)、逾時／連線失敗 $($cnt.no_response)"
        } else { $dataOk = $false; $dataNote = '沒有產生結果檔' }

        $pass = ($k6rc -eq 0) -and $dataOk -and ($state -eq 'true false 0')
        $why = @()
        if ($k6rc -ne 0) { $why += "k6 門檻未過（結束碼 $k6rc）" }
        if (-not $dataOk) { $why += '資料核對不符' }
        if ($state -ne 'true false 0') { $why += '網站容器異常' }
        $line = "{0}：{1}；{2}；容器狀態 {3}；{4}{5}" -f $mode, ($(if ($pass) { '通過' } else { "未通過（$($why -join '、')）" })), $res, $state, $dataNote, $pubNote
        Write-Host $line -ForegroundColor $(if ($pass) { 'Green' } else { 'Yellow' })
        $results += $line
        if (-not $pass) {
            $allPass = $false
            if ($mode -eq 'smoke') { Bad '單人跑通就失敗，停止後續壓測。'; break }
            if ($mode -in $pressure) { $stopPressure = $true }
            if ($state -ne 'true false 0') { Bad '壓測網站已停止或因記憶體不足被終止，停止後續壓測。'; break }
        }
    }

    $summary = @("婚禮系統壓力測試 $stamp（代號 $sfx）", "網站映像：$siteImage（與本機測試站相同）；限制 0.5 CPU／512 MB；隔離 MariaDB 11.4.13 記憶體內資料庫",
                 '公開報到查詢假設：約 150 位賓客、開放報到 30 分鐘，尖峰每分鐘 30 次（main）／60 次（margin 以上）',
                 "最少成功筆數（main 以上）：報到 $($MIN.checkin)、排座位 $($MIN.assign)、禮金 $($MIN.gift)", '') + $results
    Utf8NoBom (Join-Path $report 'report.txt') (($summary -join "`r`n") + "`r`n")
    Write-Host ''
    Write-Host "報告：$report" -ForegroundColor Cyan
    if ($allPass) { Write-Host '全部情境通過。' -ForegroundColor Green; exit 0 }
    Write-Host '有情境未通過，請把畫面與 report.txt 給 Claude。' -ForegroundColor Yellow; exit 3
}
finally {
    # 背景工作：全部停止並移除
    foreach ($j in @($jobs)) { Stop-Job $j -ErrorAction SilentlyContinue; Remove-Job $j -Force -ErrorAction SilentlyContinue }
    # 只清除本次建立的東西（依本次標籤）；準備階段在建立前就停止時不去動任何容器／網路
    if ($created) {
        Say '清除本次建立的壓測容器、網路與暫存檔…'
        $ids = @(docker ps -aq --filter "label=$LABEL" 2>$null)
        if ($ids.Count -gt 0) { docker rm -f $ids *> $null }
        if (Exists 'network' $net) { docker network rm $net *> $null }
        $leftC = @(docker ps -aq --filter "label=$LABEL" 2>$null)
        if ($leftC.Count -gt 0 -or (Exists 'network' $net)) {
            Bad "清除未完成，請執行：docker ps -aq --filter label=$LABEL | ForEach-Object { docker rm -f `$_ }; docker network rm $net"
        }
    }
    # 暫存檔：確認路徑在系統暫存資料夾內、名稱是 wedding_lt_<時間> 才刪除
    if (Test-Path -LiteralPath $tmp) {
        $full = [System.IO.Path]::GetFullPath($tmp)
        if ($full.StartsWith($tmpRoot, [System.StringComparison]::OrdinalIgnoreCase) -and ((Split-Path $full -Leaf) -eq "wedding_lt_$stamp")) {
            Remove-Item -LiteralPath $full -Recurse -Force -ErrorAction SilentlyContinue
            if (Test-Path -LiteralPath $full) { Bad "暫存資料夾刪除未完成（內含本次隨機密碼），請手動刪除：$full" }
        } else { Bad "暫存資料夾路徑不符預期，未自動刪除：$full" }
    }
    [Console]::OutputEncoding = $oldEnc
}
