# G24 migration + backups + existing local update workflow. Never uses production settings.
param([switch]$BackupDemo)
$ErrorActionPreference='Stop'
if (-not $BackupDemo) { throw 'G24 會新增資料表，必須加 -BackupDemo 才能執行。' }
$g24Repo=(Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$g24Private=Join-Path (Split-Path $g24Repo -Parent) ((Split-Path $g24Repo -Leaf)+'_private')
$g24Backup=Join-Path $g24Private 'backup_local/20261124_g24'
$g24ArchivedCheck=Join-Path $g24Repo '_封存/G24_場地桌次圖修改前_20261124/docker/real/check_copy.sql'
function Run24 { $ErrorActionPreference='Continue'; & docker @args; if ($LASTEXITCODE -ne 0) { throw ('Docker 步驟失敗：'+$args[0]) } }
function ContainerExists24([string]$Name) { $ErrorActionPreference='Continue'; & docker container inspect $Name *> $null; return ($LASTEXITCODE -eq 0) }
function UpdateApp24 {
    $ErrorActionPreference='Continue'
    & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot 'update_local.ps1') -Tag g24 -Tests auth
    if ($LASTEXITCODE -ne 0) { throw '本機換版未全部通過，請依輸出核對；遷移新增的空表保留，不自動刪表。' }
}
function Backup24([string]$Phase,[string]$CheckFile) {
    $g24Dir=Join-Path $g24Backup $Phase
    New-Item -ItemType Directory -Path $g24Dir -Force | Out-Null
    Run24 @('exec','wedding-app','tar','-czf',"/tmp/g24-program-$Phase.tgz",'-C','/var/www/html/wedding','.')
    Run24 @('cp',"wedding-app:/tmp/g24-program-$Phase.tgz",(Join-Path $g24Dir 'program.tgz'))
    Run24 @('cp',(Join-Path $PSScriptRoot 'g24_db.sh'),'wedding-demo-db:/tmp/g24_db.sh')
    Run24 @('cp',$CheckFile,'wedding-demo-db:/tmp/g24-check.sql')
    Run24 @('exec','wedding-demo-db','sh','/tmp/g24_db.sh','dump')
    Run24 @('exec','wedding-demo-db','sh','/tmp/g24_db.sh','check')
    Run24 @('exec','wedding-demo-db','sh','/tmp/g24_db.sh','restore-check')
    Run24 @('cp','wedding-demo-db:/tmp/g24-demo.sql',(Join-Path $g24Dir 'demo.sql'))
    Run24 @('cp','wedding-demo-db:/tmp/g24-check.txt',(Join-Path $g24Dir 'check.txt'))
    Write-Host "$Phase：程式與示範庫備份、還原核對完成" -ForegroundColor Green
}
Push-Location $g24Repo
try {
    Run24 @('version','--format','{{.Server.Version}}')
    if (Test-Path -LiteralPath $g24Backup) { throw 'G24 備份資料夾已存在，停止以免覆蓋；先核對上次執行進度。' }
    if (!(Test-Path -LiteralPath $g24ArchivedCheck)) { throw '找不到修改前核對檔。' }
    if (ContainerExists24 'wedding-app-before-g24') { throw 'G24 退回點已存在，停止以免覆蓋。' }
    Backup24 'before' $g24ArchivedCheck
    Run24 @('cp',(Join-Path $g24Repo 'docker/migrations/g24_apply.sh'),'wedding-demo-db:/tmp/g24_apply.sh')
    Run24 @('cp',(Join-Path $g24Repo 'docker/migrations/20261124_seating_floorplans_schema.sql'),'wedding-demo-db:/tmp/20261124_seating_floorplans_schema.sql')
    Run24 @('exec','wedding-demo-db','sh','/tmp/g24_db.sh','migrate')
    UpdateApp24
    Run24 @('cp',(Join-Path $g24Repo 'tests/g24_seating_smoke.php'),'wedding-app:/tmp/g24_seating_smoke.php')
    Run24 @('exec','-u','www-data','wedding-app','php','/tmp/g24_seating_smoke.php')
    # Compare existing tables using the pre-migration check: the new empty table is the only change.
    Run24 @('cp',$g24ArchivedCheck,'wedding-demo-db:/tmp/g24-check.sql')
    Run24 @('exec','wedding-demo-db','sh','/tmp/g24_db.sh','check')
    $g24Current=Join-Path $g24Backup 'existing-rows-after.txt'
    Run24 @('cp','wedding-demo-db:/tmp/g24-check.txt',$g24Current)
    if ((Get-FileHash -LiteralPath $g24Current).Hash -ne (Get-FileHash -LiteralPath (Join-Path $g24Backup 'before/check.txt')).Hash) { throw '原有資料指紋不同，停止並保留備份。' }
    Backup24 'after' (Join-Path $g24Repo 'docker/real/check_copy.sql')
    Write-Host 'G24 本機更新完成，請人工驗收：http://127.0.0.1:8080/wedding/pages/seats.php' -ForegroundColor Green
    Write-Host "備份：$g24Backup；退回點：wedding-app-before-g24"
} finally { Pop-Location }
