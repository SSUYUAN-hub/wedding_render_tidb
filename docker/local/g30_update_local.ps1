# G30 migration (budget_details) + backups + existing local update workflow. Never uses production settings.
param([switch]$BackupDemo)
$ErrorActionPreference='Stop'
if (-not $BackupDemo) { throw 'G30 會新增資料表，必須加 -BackupDemo 才能執行。' }
$g30Repo=(Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$g30Private=Join-Path (Split-Path $g30Repo -Parent) ((Split-Path $g30Repo -Leaf)+'_private')
$g30Backup=Join-Path $g30Private 'backup_local/20261124_g30'
$g30ArchivedCheck=Join-Path $g30Repo '_封存/G30_預算細項修改前_20261124/docker/real/check_copy.sql'
function Run30 { $ErrorActionPreference='Continue'; & docker @args; if ($LASTEXITCODE -ne 0) { throw ('Docker 步驟失敗：'+$args[0]) } }
function ContainerExists30([string]$Name) { $ErrorActionPreference='Continue'; & docker container inspect $Name *> $null; return ($LASTEXITCODE -eq 0) }
function UpdateApp30 {
    $ErrorActionPreference='Continue'
    & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot 'update_local.ps1') -Tag g30 -Tests auth
    if ($LASTEXITCODE -ne 0) { throw '本機換版未全部通過，請依輸出核對；遷移新增的空表保留，不自動刪表。' }
}
function Backup30([string]$Phase,[string]$CheckFile) {
    $g30Dir=Join-Path $g30Backup $Phase
    New-Item -ItemType Directory -Path $g30Dir -Force | Out-Null
    Run30 @('exec','wedding-app','tar','-czf',"/tmp/g30-program-$Phase.tgz",'-C','/var/www/html/wedding','.')
    Run30 @('cp',"wedding-app:/tmp/g30-program-$Phase.tgz",(Join-Path $g30Dir 'program.tgz'))
    Run30 @('cp',(Join-Path $PSScriptRoot 'g30_db.sh'),'wedding-demo-db:/tmp/g30_db.sh')
    Run30 @('cp',$CheckFile,'wedding-demo-db:/tmp/g30-check.sql')
    Run30 @('exec','wedding-demo-db','sh','/tmp/g30_db.sh','dump')
    Run30 @('exec','wedding-demo-db','sh','/tmp/g30_db.sh','check')
    Run30 @('exec','wedding-demo-db','sh','/tmp/g30_db.sh','restore-check')
    Run30 @('cp','wedding-demo-db:/tmp/g30-demo.sql',(Join-Path $g30Dir 'demo.sql'))
    Run30 @('cp','wedding-demo-db:/tmp/g30-check.txt',(Join-Path $g30Dir 'check.txt'))
    Write-Host "$Phase：程式與示範庫備份、還原核對完成" -ForegroundColor Green
}
Push-Location $g30Repo
try {
    Run30 @('version','--format','{{.Server.Version}}')
    if (Test-Path -LiteralPath $g30Backup) { throw 'G30 備份資料夾已存在，停止以免覆蓋；先核對上次執行進度。' }
    if (!(Test-Path -LiteralPath $g30ArchivedCheck)) { throw '找不到修改前核對檔。' }
    if (ContainerExists30 'wedding-app-before-g30') { throw 'G30 退回點已存在，停止以免覆蓋。' }
    Backup30 'before' $g30ArchivedCheck
    Run30 @('cp',(Join-Path $g30Repo 'docker/migrations/g30_apply.sh'),'wedding-demo-db:/tmp/g30_apply.sh')
    Run30 @('cp',(Join-Path $g30Repo 'docker/migrations/20261124_budget_details_schema.sql'),'wedding-demo-db:/tmp/20261124_budget_details_schema.sql')
    Run30 @('exec','wedding-demo-db','sh','/tmp/g30_db.sh','migrate')
    UpdateApp30
    # Compare existing tables using the pre-migration check: the new empty table is the only change.
    Run30 @('cp',$g30ArchivedCheck,'wedding-demo-db:/tmp/g30-check.sql')
    Run30 @('exec','wedding-demo-db','sh','/tmp/g30_db.sh','check')
    $g30Current=Join-Path $g30Backup 'existing-rows-after.txt'
    Run30 @('cp','wedding-demo-db:/tmp/g30-check.txt',$g30Current)
    if ((Get-FileHash -LiteralPath $g30Current).Hash -ne (Get-FileHash -LiteralPath (Join-Path $g30Backup 'before/check.txt')).Hash) { throw '原有資料指紋不同，停止並保留備份。' }
    Backup30 'after' (Join-Path $g30Repo 'docker/real/check_copy.sql')
    Write-Host 'G30 本機更新完成，請人工驗收：http://127.0.0.1:8080/wedding/pages/budget.php' -ForegroundColor Green
    Write-Host "備份：$g30Backup；退回點：wedding-app-before-g30"
} finally { Pop-Location }
