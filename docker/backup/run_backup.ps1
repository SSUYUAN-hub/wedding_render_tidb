# 正式 TiDB 一鍵備份與還原核對（2026-10-25，使用者同意「合併成一個指令」）
# 用法（PowerShell，在專案資料夾）：
#   powershell -ExecutionPolicy Bypass -File docker\backup\run_backup.ps1
#   powershell -ExecutionPolicy Bypass -File docker\backup\run_backup.ps1 -Name 20261101_日常 -Chk 核對檔資料夾
# 依序：預檢 → snapcheck（取快照點＋正式庫核對檔）→ Dumpling 匯出 → 隔離還原（--network none）→ 比對 → 清除暫時容器。
# 任一步失敗就停止並顯示失敗在哪一步；不改正式庫、不覆寫既有備份資料夾。
# -Name：備份資料夾名稱（放在 private\backup_tidb\ 底下），預設為執行當下的 yyyyMMdd_HHmm。
# -Chk：核對檔資料夾（內含 check_copy.sql），預設為專案 docker\real（與正式庫現行結構相符時使用）；
#       正式庫結構變更前的備份，要指定該次修改前封存的 docker\real。
# 依固定流程第 8 點，本腳本只由使用者執行。
# 結束碼：0＝備份成功且已清除暫時容器；1＝失敗；2＝備份核對成功，但暫時容器沒有清除（照畫面指示手動清除）。
param(
    [string]$Name = (Get-Date -Format 'yyyyMMdd_HHmm'),
    [string]$Chk = ''
)
# 外部指令（docker、fc.exe）一律以結束碼判斷成敗；不用 Stop，避免 Windows PowerShell 把 stderr 當成例外
$ErrorActionPreference = 'Continue'

function Stop-Backup([string]$step) {
    Write-Host ''
    Write-Host "備份失敗：$step。已停止，沒有繼續後面的步驟。" -ForegroundColor Red
    exit 1
}

# 路徑：由腳本位置推得，不寫死中文路徑
$repo = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$priv = Join-Path (Split-Path $repo -Parent) ((Split-Path $repo -Leaf) + '_private')
$docker = Join-Path $repo 'docker'
$cnf = Join-Path $priv 'tidb'
if ($Chk -eq '') { $Chk = Join-Path $docker 'real' }
if ($Name -notmatch '^[0-9A-Za-z_\-一-鿿]+$') { Stop-Backup '資料夾名稱只能用英數字、底線、減號或中文' }
$bk = Join-Path (Join-Path $priv 'backup_tidb') $Name
$restore = 'bk-restore-' + (Get-Date -Format 'yyyyMMddHHmmss')

Write-Host "備份資料夾：$bk"
Write-Host "核對檔資料夾：$Chk"

# 0. 預檢（都在連線正式庫之前）
Write-Host '[0/5] 預檢'
foreach ($img in @('mysql:8.4', 'pingcap/dumpling:v8.5.3')) {
    docker image inspect $img --format '{{.Id}}' *> $null
    if ($LASTEXITCODE -ne 0) { Stop-Backup "本機沒有映像 $img（請先 docker pull $img 再重跑）" }
}
if (-not (Test-Path -LiteralPath (Join-Path $cnf 'admin.cnf'))) { Stop-Backup '找不到 private\tidb\admin.cnf' }
if (-not (Test-Path -LiteralPath (Join-Path $Chk 'check_copy.sql'))) { Stop-Backup '核對檔資料夾裡沒有 check_copy.sql' }
if (Test-Path -LiteralPath $bk) { Stop-Backup '備份資料夾已存在（不覆寫；請換一個 -Name）' }
docker run --rm --network none --entrypoint sh -v "${docker}:/sql:ro" pingcap/dumpling:v8.5.3 /sql/backup/dumpling_backup.sh check
if ($LASTEXITCODE -ne 0) { Stop-Backup 'Dumpling 工具檢查' }
try { New-Item -ItemType Directory -Path $bk -ErrorAction Stop | Out-Null } catch { Stop-Backup '建立備份資料夾' }

# 1. 取快照點＋正式庫核對檔
Write-Host '[1/5] 取快照點與正式庫核對檔'
docker run --rm -v "${docker}:/sql:ro" -v "${cnf}:/cnf:ro" -v "${Chk}:/chk:ro" -v "${bk}:/bk" mysql:8.4 sh /sql/backup/sqldump_backup.sh snapcheck
if ($LASTEXITCODE -ne 0) { Stop-Backup '取快照點（snapcheck）' }

# 2. 同一快照點匯出
Write-Host '[2/5] Dumpling 匯出'
docker run --rm --entrypoint sh -v "${docker}:/sql:ro" -v "${cnf}:/cnf:ro" -v "${bk}:/bk" pingcap/dumpling:v8.5.3 /sql/backup/dumpling_backup.sh dump
if ($LASTEXITCODE -ne 0) { Stop-Backup 'Dumpling 匯出' }

# 3. 隔離還原（不連網路、資料只在記憶體）；無論成功與否都清除暫時容器
Write-Host '[3/5] 隔離還原'
$restoreOk = $false
$cleanOk = $false
try {
    docker run -d --name $restore --network none --tmpfs /var/lib/mysql -e MYSQL_ALLOW_EMPTY_PASSWORD=yes -v "${docker}:/sql:ro" -v "${Chk}:/chk:ro" -v "${bk}:/bk" mysql:8.4 | Out-Null
    if ($LASTEXITCODE -eq 0) {
        docker exec $restore sh /sql/backup/sqldump_backup.sh restore_dump
        if ($LASTEXITCODE -eq 0) { $restoreOk = $true }
    } else { Write-Host '建立隔離還原容器失敗' }
} finally {
    Write-Host '[4/5] 清除暫時容器'
    docker rm -f $restore *> $null
    # F1（2026-10-26）：確認容器真的不存在，不只看 rm 的結束碼（容器沒建立成功時 rm 也會失敗）
    docker container inspect $restore *> $null
    $cleanOk = ($LASTEXITCODE -ne 0)
}
$cleanMsg = "暫時容器 $restore 沒有清除，請執行：docker rm -f $restore"
if (-not $cleanOk) { Write-Host $cleanMsg -ForegroundColor Yellow }
if (-not $restoreOk) { Stop-Backup '隔離還原（restore_dump）' }

# 5. 比對
Write-Host '[5/5] 比對正式庫與還原後的核對檔'
fc.exe /b (Join-Path $bk 'prod_check.txt') (Join-Path $bk 'restore_check.txt')
if ($LASTEXITCODE -ne 0) { Stop-Backup '核對檔不一致（這份備份不能用）' }

Write-Host ''
if (-not $cleanOk) {
    Write-Host "備份還原核對成功：$bk" -ForegroundColor Yellow
    Write-Host "但$cleanMsg" -ForegroundColor Yellow
    exit 2
}
Write-Host "備份成功：$bk" -ForegroundColor Green
exit 0
