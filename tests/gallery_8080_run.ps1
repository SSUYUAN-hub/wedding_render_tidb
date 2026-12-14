# Runs the gallery browser tests against the 8080 local test site (wedding-app + wedding-demo-db).
# 1. Creates temporary gtest_ staff accounts, family members and 2 published sample albums (tests/gallery_8080_fixture.php).
# 2. Runs the selected tests.
# 3. Always removes those rows again, even when a test fails. Your own accounts and albums are never touched.
# Passwords are random, stay in %TEMP%\wedding-gallery-8080\accounts.json only during the run, and are never printed.
# Usage: powershell -ExecutionPolicy Bypass -File tests\gallery_8080_run.ps1 [-Tests web,album,entry]
param([string[]]$Tests = @('web', 'album', 'entry'))
$ErrorActionPreference = 'Stop'
[Console]::OutputEncoding = [Text.Encoding]::UTF8
$repo = Split-Path -Parent $PSScriptRoot
$qa = Join-Path $env:TEMP 'wedding-gallery-8080'
$manifest = Join-Path $env:TEMP 'wedding-gallery-q95-sample-20261212\manifest.jsonl'
$accounts = Join-Path $qa 'accounts.json'
$inside = '/tmp/gtest-fixture.json'

function Invoke-Native([scriptblock]$Command) {
    $previous = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    try { & $Command 2>&1 | ForEach-Object { "$_" } } finally { $ErrorActionPreference = $previous }
}
function Invoke-Fixture([string[]]$Arguments) {
    Invoke-Native { docker exec -u www-data -e GALLERY_8080_FIXTURE=yes wedding-app php /tmp/gallery_8080_fixture.php @Arguments } | Write-Host
    return $LASTEXITCODE
}

$known = @{ web = 'gallery_web_test.cjs'; album = 'gallery_album_test.cjs'; entry = 'gallery_entry_test.cjs' }
foreach ($name in $Tests) { if (-not $known.ContainsKey($name)) { throw "未知的測試：$name（可用 web、album、entry）" } }
if ((Invoke-Native { docker ps -q --filter 'name=^wedding-app$' }) -eq $null) { throw '8080 的 wedding-app 容器沒有在執行' }
# node may be missing from PATH (for example in a shell opened before Node.js was installed): fall back to known locations.
$node = (Get-Command node -ErrorAction SilentlyContinue | Select-Object -First 1).Source
if (-not $node) {
    $node = @("$env:ProgramFiles\nodejs\node.exe", "$env:USERPROFILE\.cache\codex-runtimes\codex-primary-runtime\dependencies\node\bin\node.exe") |
        Where-Object { Test-Path $_ } | Select-Object -First 1
}
if (-not $node) { throw '找不到 node.exe，請先安裝 Node.js' }
if (-not (Test-Path $manifest)) { throw "找不到樣本照片清單：$manifest" }
New-Item -ItemType Directory -Force $qa | Out-Null
if (Test-Path $accounts) { throw "上次的測試資料紀錄還在：$accounts。先確認已清除再刪除這個檔案。" }

Invoke-Native { docker cp "$repo\tests\gallery_8080_fixture.php" wedding-app:/tmp/gallery_8080_fixture.php } | Out-Null
Invoke-Native { docker cp $manifest wedding-app:/tmp/gtest-manifest.jsonl } | Out-Null
# Small PNG the admin test uploads; generated in the container with the same Pillow the photo processor uses.
Invoke-Native { docker exec wedding-app /opt/gallery-venv/bin/python -c "from PIL import Image; Image.new('RGB',(640,480),(176,141,87)).save('/tmp/gtest-upload.png')" } | Out-Null
Invoke-Native { docker cp wedding-app:/tmp/gtest-upload.png (Join-Path $qa 'upload-check.png') } | Out-Null

$failed = @()
try {
    $code = Invoke-Fixture @('setup', '/tmp/gtest-manifest.jsonl', $inside)
    if ($code -ne 0) { throw "建立測試資料失敗（$code），以下清除已建立的部分" }
    Invoke-Native { docker cp "wedding-app:$inside" $accounts } | Out-Null
    $env:GALLERY_QA_DIR = $qa; $env:GALLERY_TEST_ORIGIN = 'http://127.0.0.1:8080'
    foreach ($name in $Tests) {
        Write-Host "== $name"
        Invoke-Native { & $node (Join-Path $repo "tests\$($known[$name])") } | Write-Host
        if ($LASTEXITCODE -ne 0) { $failed += $name }
    }
} finally {
    # Teardown reads the copy kept in the container; ZIPs still being built make it wait and retry.
    $code = 0
    Invoke-Native { docker exec wedding-app test -f $inside } | Out-Null
    if ($LASTEXITCODE -ne 0) { Write-Host '沒有測試資料需要清除' } else { $code = 1 }
    for ($try = 1; $try -le 10 -and $code -ne 0; $try++) {
        $code = Invoke-Fixture @('teardown', $inside)
        if ($code -eq 4) { Start-Sleep -Seconds 6 } elseif ($code -ne 0) { break }
    }
    if ($code -eq 0) {
        Invoke-Native { docker exec -u root wedding-app rm -f $inside /tmp/gtest-manifest.jsonl /tmp/gtest-upload.png /tmp/gallery_8080_fixture.php } | Out-Null
        Remove-Item -Force $accounts -ErrorAction SilentlyContinue
    } else {
        Write-Host "清除測試資料失敗（$code）。保留 $accounts，修正後重跑：docker exec -u www-data -e GALLERY_8080_FIXTURE=yes wedding-app php /tmp/gallery_8080_fixture.php teardown $inside"
    }
}
if ($failed.Count) { Write-Host "失敗：$($failed -join ', ')"; exit 1 }
Write-Host '8080 相簿測試全部通過，測試資料已清除'
