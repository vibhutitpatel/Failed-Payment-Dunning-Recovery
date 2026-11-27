# Smart Payment Recovery - local development environment check (Windows PowerShell)
# Usage (from repo root):  powershell -ExecutionPolicy Bypass -File scripts\check-dev-env.ps1
# Read-only: installs nothing, changes nothing.

$ErrorActionPreference = 'SilentlyContinue'

function Check-Cmd($name, $versionArgs = '--version') {
    $cmd = Get-Command $name -ErrorAction SilentlyContinue
    if ($cmd) {
        $v = (& $name $versionArgs 2>&1 | Select-Object -First 1)
        Write-Host ("OK    {0,-10} {1}" -f $name, $v) -ForegroundColor Green
    } else {
        Write-Host ("MISS  {0,-10} not on PATH" -f $name) -ForegroundColor Red
    }
}

Write-Host "`n== Core tools ==" -ForegroundColor Cyan
Check-Cmd php
Check-Cmd composer
Check-Cmd git
Check-Cmd node
Check-Cmd npm
Check-Cmd npx
Check-Cmd docker
Check-Cmd wp
Check-Cmd gh
Check-Cmd svn

Write-Host "`n== PHP extensions needed by WP/WC tests ==" -ForegroundColor Cyan
if (Get-Command php -ErrorAction SilentlyContinue) {
    $mods = (php -m) -join ' '
    foreach ($ext in 'mysqli','curl','mbstring','intl','xml','zip','openssl','gd','sodium') {
        if ($mods -match "(?i)\b$ext\b") { Write-Host "OK    $ext" -ForegroundColor Green }
        else { Write-Host "MISS  $ext" -ForegroundColor Red }
    }
}

Write-Host "`n== Project QA tools (vendor/bin, after composer install) ==" -ForegroundColor Cyan
foreach ($t in 'phpcs','phpcbf','phpstan','phpunit') {
    if (Test-Path "vendor\bin\$t") { Write-Host "OK    $t (vendor)" -ForegroundColor Green }
    elseif (Get-Command $t -ErrorAction SilentlyContinue) { Write-Host "OK    $t (global)" -ForegroundColor Yellow }
    else { Write-Host "MISS  $t" -ForegroundColor Red }
}
if (Test-Path "vendor\bin\phpcs") {
    Write-Host "PHPCS standards:" ; & vendor\bin\phpcs -i
}

Write-Host "`n== GitHub auth ==" -ForegroundColor Cyan
if (Get-Command gh -ErrorAction SilentlyContinue) { gh auth status 2>&1 | Select-Object -First 4 }

Write-Host "`n== Secret hygiene (should list nothing) ==" -ForegroundColor Cyan
git ls-files | Select-String -Pattern '\.env$|\.env\.|wp-config\.php|\.sql(\.gz)?$|auth\.json'
Write-Host "Done."
