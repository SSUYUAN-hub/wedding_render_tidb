# 本機測試站一鍵更新與退回（B3，2026-10-27，使用者同意）
# 用法（PowerShell，在專案資料夾）：
#   更新：powershell -ExecutionPolicy Bypass -File docker\local\update_local.ps1 -Tag g5
#   指定測試：... -Tag g5 -Tests auth,rsvp,ratelimit   （預設只跑 auth；rsvp、ratelimit 會在示範庫留下測試紀錄）
#   退回：powershell -ExecutionPolicy Bypass -File docker\local\update_local.ps1 -Tag g5 -Rollback
# 只動本機的 wedding-app 容器與映像，不碰正式 TiDB、不改示範庫結構；不支援需要資料庫遷移的更新。
# 結束碼：0＝完成；1＝更新前就停止（網站沒變）；2＝新版起不來，已自動退回舊版；3＝已更新，但自動測試沒有全過；4＝退回失敗，需人工處理。
param(
    [Parameter(Mandatory = $true)][string]$Tag,
    [string]$Tests = 'auth',
    [switch]$Rollback,
    [string]$HealthUrl = 'http://127.0.0.1:8080/wedding/healthz.php?db=1',
    [int]$HealthTries = 30
)
# 外部指令一律以結束碼判斷；不用 Stop，避免 Windows PowerShell 把 docker 的 stderr 當成例外
$ErrorActionPreference = 'Continue'
# 本機健康檢查直接連線，不經過系統代理伺服器
try { [System.Net.WebRequest]::DefaultWebProxy = New-Object System.Net.WebProxy } catch { }

$repo = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$priv = Join-Path (Split-Path $repo -Parent) ((Split-Path $repo -Leaf) + '_private')
$envFile = Join-Path (Join-Path $priv 'demo') 'demo.env'
$app = 'wedding-app'
$db = 'wedding-demo-db'
$oldName = "wedding-app-before-$Tag"
$oldImage = "wedding-app:before-$Tag"
$newImage = "wedding-app:$Tag"

function Say([string]$m) { Write-Host $m }
function Fail([string]$m, [int]$code) {
    Write-Host ''
    Write-Host $m -ForegroundColor Red
    exit $code
}
function Exists-Container([string]$n) { docker container inspect $n *> $null; return ($LASTEXITCODE -eq 0) }
function Exists-Image([string]$n) { docker image inspect $n *> $null; return ($LASTEXITCODE -eq 0) }
function Wait-Health {
    for ($i = 0; $i -lt $HealthTries; $i++) {
        try {
            $r = Invoke-WebRequest -UseBasicParsing -TimeoutSec 5 -Uri $HealthUrl
            $c = $r.Content
            if ($c -is [byte[]]) { $c = [System.Text.Encoding]::UTF8.GetString($c) }
            if ($r.StatusCode -eq 200 -and "$c" -match '"db"\s*:\s*true') { return $true }
        } catch { }
        Start-Sleep -Seconds 2
    }
    return $false
}
function Start-App {
    docker create --name $app --network wedding-app-local -p 127.0.0.1:8080:8080 --env-file $envFile -e SESSION_COOKIE_SECURE=0 wedding-app:local | Out-Null
    if ($LASTEXITCODE -ne 0) { return $false }
    docker network connect wedding-demo-net $app
    if ($LASTEXITCODE -ne 0) { return $false }
    docker start $app | Out-Null
    return ($LASTEXITCODE -eq 0)
}
# 把舊容器換回來（新容器刪除；舊映像恢復成 wedding-app:local）
function Restore-Old {
    docker rm -f $app *> $null
    if (Exists-Container $app) { return $false }
    docker rename $oldName $app
    if ($LASTEXITCODE -ne 0) { return $false }
    docker tag $oldImage wedding-app:local
    if ($LASTEXITCODE -ne 0) { return $false }
    docker start $app | Out-Null
    if ($LASTEXITCODE -ne 0) { return $false }
    return (Wait-Health)
}

if ($Tag -cnotmatch '^[a-z0-9][a-z0-9_.-]{0,40}$') { Fail '代號只能用小寫英文、數字、底線、點、減號（例如 g5）。' 1 }
docker version *> $null
if ($LASTEXITCODE -ne 0) { Fail 'Docker 沒有在執行，請先開啟 Docker Desktop。' 1 }

# ---------- 退回 ----------
if ($Rollback) {
    Say "[退回] 換回 $oldName"
    if (-not (Exists-Container $oldName)) { Fail "找不到舊容器 $oldName，無法退回。" 1 }
    if (-not (Exists-Image $oldImage)) { Fail "找不到舊映像 $oldImage，無法退回。" 1 }
    if (Restore-Old) {
        Write-Host ''
        Write-Host "已退回舊版：http://127.0.0.1:8080/wedding/" -ForegroundColor Green
        Say "（新版映像 $newImage 保留未刪；之後要重新更新，請換一個新代號）"
        exit 0
    }
    Fail "退回失敗，請截圖給 Claude。可先執行：docker ps -a --filter name=wedding-app" 4
}

# ---------- 更新 ----------
Say "[0/6] 預檢"
if (-not (Test-Path -LiteralPath $envFile)) { Fail '找不到 private\demo\demo.env。' 1 }
if (-not (Exists-Container $app)) { Fail "找不到目前的 $app 容器，沒有可保留的舊版，已停止。" 1 }
if (Exists-Container $oldName) { Fail "已經有 $oldName（上一個同代號的退回點），請換一個新代號。" 1 }
if (Exists-Image $oldImage) { Fail "已經有映像 $oldImage，請換一個新代號。" 1 }
$testMap = @{ 'auth' = 'auth_smoke.php'; 'rsvp' = 'rsvp_smoke.php'; 'ratelimit' = 'ratelimit_smoke.php' }
$testList = @()
foreach ($t in ($Tests -split ',')) {
    $t = $t.Trim().ToLower()
    if ($t -eq '' -or $t -eq 'none') { continue }
    if (-not $testMap.ContainsKey($t)) { Fail "不認得的測試名稱：$t（可用 auth、rsvp、ratelimit、none）" 1 }
    $f = Join-Path (Join-Path $repo 'tests') $testMap[$t]
    if (-not (Test-Path -LiteralPath $f)) { Fail "找不到測試檔 tests\$($testMap[$t])" 1 }
    $testList += $f
}

Say "[1/6] 確認示範資料庫 $db"
$running = (docker inspect -f '{{.State.Running}}' $db 2>$null)
if ($LASTEXITCODE -ne 0) { Fail "找不到示範資料庫容器 $db。" 1 }
if ("$running".Trim() -ne 'true') {
    docker start $db | Out-Null
    if ($LASTEXITCODE -ne 0) { Fail "示範資料庫 $db 啟動失敗。" 1 }
}
$ready = $false
for ($i = 0; $i -lt 30; $i++) {
    $h = "$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' $db 2>$null)".Trim()
    if ($h -eq 'healthy') { $ready = $true; break }
    if ($h -eq 'none') { Start-Sleep -Seconds 5; $ready = $true; break }
    Start-Sleep -Seconds 2
}
if (-not $ready) { Fail "示範資料庫 $db 一直沒有就緒，已停止（網站沒變）。" 1 }

Say "[2/6] 建立新版映像 $newImage"
docker build -t $newImage $repo
if ($LASTEXITCODE -ne 0) { Fail '建立新版映像失敗，已停止（網站沒變）。' 1 }

Say "[3/6] 保留退回點：$oldName、$oldImage"
$curImageId = "$(docker inspect -f '{{.Image}}' $app 2>$null)".Trim()
if ($curImageId -eq '') { Fail '讀不到目前網站使用的映像，已停止（網站沒變）。' 1 }
docker tag $curImageId $oldImage
if ($LASTEXITCODE -ne 0) { Fail '舊映像加標籤失敗，已停止（網站沒變）。' 1 }
docker stop $app | Out-Null
if ($LASTEXITCODE -ne 0) { Fail '停止目前網站失敗，已停止。' 1 }
docker rename $app $oldName
if ($LASTEXITCODE -ne 0) {
    docker start $app | Out-Null
    Fail '舊容器改名失敗，已重新啟動原網站並停止。' 1
}

Say "[4/6] 換上新版並啟動"
docker tag $newImage wedding-app:local
$started = ($LASTEXITCODE -eq 0) -and (Start-App)

Say "[5/6] 健康檢查 $HealthUrl"
if (-not ($started -and (Wait-Health))) {
    Write-Host '新版沒有正常啟動，自動退回舊版…' -ForegroundColor Yellow
    if (Restore-Old) { Fail '新版沒有正常啟動，已自動退回舊版（網站恢復成更新前）。請截圖給 Claude。' 2 }
    Fail '新版沒有正常啟動，而且自動退回也失敗，請截圖給 Claude。' 4
}

Say "[6/6] 自動測試"
$testFail = @()
foreach ($f in $testList) {
    $leaf = Split-Path $f -Leaf
    Say "  - $leaf"
    docker cp $f "${app}:/tmp/$leaf"
    if ($LASTEXITCODE -ne 0) { $testFail += $leaf; continue }
    docker exec -u www-data $app php "/tmp/$leaf"
    if ($LASTEXITCODE -ne 0) { $testFail += $leaf }
    docker exec $app rm -f "/tmp/$leaf" *> $null
}

Write-Host ''
Say "測試站：http://127.0.0.1:8080/wedding/"
Say "保留的舊版：容器 $oldName、映像 $oldImage"
Say "要退回：powershell -ExecutionPolicy Bypass -File docker\local\update_local.ps1 -Tag $Tag -Rollback"
if ($testFail.Count -gt 0) {
    Write-Host "已換上新版，但這些測試沒有通過：$($testFail -join '、')（沒有自動退回，請截圖給 Claude）" -ForegroundColor Yellow
    exit 3
}
if ($testList.Count -eq 0) { Write-Host "本機測試站已更新為 $newImage（這次沒有指定自動測試）。" -ForegroundColor Green; exit 0 }
Write-Host "本機測試站已更新為 $newImage，自動測試全部通過。" -ForegroundColor Green
exit 0
