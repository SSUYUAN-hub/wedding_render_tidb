# GA40 gallery (GA1 five tables + GA2 gallery_jobs + GA37 medium columns) migration + backups + existing local update workflow. Never uses production settings.
param([switch]$BackupDemo)
$ErrorActionPreference='Stop'
if (-not $BackupDemo) { throw 'GA40 會新增相簿資料表，必須加 -BackupDemo 才能執行。' }
$ga40Repo=(Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$ga40Private=Join-Path (Split-Path $ga40Repo -Parent) ((Split-Path $ga40Repo -Leaf)+'_private')
$ga40Backup=Join-Path $ga40Private 'backup_local/20261214_ga40'
$ga40ArchivedCheck=Join-Path $ga40Repo '_封存/GA1_相簿基礎工具修改前_20261212/docker/real/check_copy.sql'
function Run30 { $ErrorActionPreference='Continue'; & docker @args; if ($LASTEXITCODE -ne 0) { throw ('Docker 步驟失敗：'+$args[0]) } }
function ContainerExists30([string]$Name) { $ErrorActionPreference='Continue'; & docker container inspect $Name *> $null; return ($LASTEXITCODE -eq 0) }
function UpdateApp30 {
    $ErrorActionPreference='Continue'
    & powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot 'update_local.ps1') -Tag ga40 -Tests auth
    if ($LASTEXITCODE -ne 0) { throw '本機換版未全部通過，請依輸出核對；遷移新增的空表保留，不自動刪表。' }
}
function Backup30([string]$Phase,[string]$CheckFile) {
    $ga40Dir=Join-Path $ga40Backup $Phase
    New-Item -ItemType Directory -Path $ga40Dir -Force | Out-Null
    Run30 @('exec','wedding-app','tar','-czf',"/tmp/ga40-program-$Phase.tgz",'-C','/var/www/html/wedding','.')
    Run30 @('cp',"wedding-app:/tmp/ga40-program-$Phase.tgz",(Join-Path $ga40Dir 'program.tgz'))
    Run30 @('cp',(Join-Path $PSScriptRoot 'ga40_db.sh'),'wedding-demo-db:/tmp/ga40_db.sh')
    Run30 @('cp',$CheckFile,'wedding-demo-db:/tmp/ga40-check.sql')
    Run30 @('exec','wedding-demo-db','sh','/tmp/ga40_db.sh','dump')
    Run30 @('exec','wedding-demo-db','sh','/tmp/ga40_db.sh','check')
    Run30 @('exec','wedding-demo-db','sh','/tmp/ga40_db.sh','restore-check')
    Run30 @('cp','wedding-demo-db:/tmp/ga40-demo.sql',(Join-Path $ga40Dir 'demo.sql'))
    Run30 @('cp','wedding-demo-db:/tmp/ga40-check.txt',(Join-Path $ga40Dir 'check.txt'))
    Write-Host "$Phase：程式與示範庫備份、還原核對完成" -ForegroundColor Green
}
Push-Location $ga40Repo
try {
    Run30 @('version','--format','{{.Server.Version}}')
    if (Test-Path -LiteralPath $ga40Backup) { throw 'GA40 備份資料夾已存在，停止以免覆蓋；先核對上次執行進度。' }
    if (!(Test-Path -LiteralPath $ga40ArchivedCheck)) { throw '找不到修改前核對檔。' }
    if (ContainerExists30 'wedding-app-before-ga40') { throw 'GA40 退回點已存在，停止以免覆蓋。' }
    Backup30 'before' $ga40ArchivedCheck
    Run30 @('cp',(Join-Path $ga40Repo 'docker/migrations/ga1_apply.sh'),'wedding-demo-db:/tmp/ga1_apply.sh')
    Run30 @('cp',(Join-Path $ga40Repo 'docker/migrations/20261212_gallery_schema.sql'),'wedding-demo-db:/tmp/20261212_gallery_schema.sql')
    Run30 @('cp',(Join-Path $ga40Repo 'docker/migrations/ga2_apply.sh'),'wedding-demo-db:/tmp/ga2_apply.sh')
    Run30 @('cp',(Join-Path $ga40Repo 'docker/migrations/20261212_gallery_jobs.sql'),'wedding-demo-db:/tmp/20261212_gallery_jobs.sql')
    Run30 @('cp',(Join-Path $ga40Repo 'docker/migrations/ga37_apply.sh'),'wedding-demo-db:/tmp/ga37_apply.sh')
    Run30 @('cp',(Join-Path $ga40Repo 'docker/migrations/20261214_gallery_medium.sql'),'wedding-demo-db:/tmp/20261214_gallery_medium.sql')
    Run30 @('exec','wedding-demo-db','sh','/tmp/ga40_db.sh','migrate')
    UpdateApp30
    # Compare existing tables using the pre-migration check: the new empty gallery tables are the only change.
    Run30 @('cp',$ga40ArchivedCheck,'wedding-demo-db:/tmp/ga40-check.sql')
    Run30 @('exec','wedding-demo-db','sh','/tmp/ga40_db.sh','check')
    $ga40Current=Join-Path $ga40Backup 'existing-rows-after.txt'
    Run30 @('cp','wedding-demo-db:/tmp/ga40-check.txt',$ga40Current)
    if ((Get-FileHash -LiteralPath $ga40Current).Hash -ne (Get-FileHash -LiteralPath (Join-Path $ga40Backup 'before/check.txt')).Hash) { throw '原有資料指紋不同，停止並保留備份。' }
    Backup30 'after' (Join-Path $ga40Repo 'docker/real/check_copy.sql')
    Write-Host 'GA40 本機更新完成（相簿功能需在 demo.env 加入相簿設定後重建容器才會啟用）：http://127.0.0.1:8080/wedding/' -ForegroundColor Green
    Write-Host "備份：$ga40Backup；退回點：wedding-app-before-ga40"
} finally { Pop-Location }
