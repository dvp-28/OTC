<#
.SYNOPSIS
    Installs the LMS on a new PC from a folder made by offline-export.ps1.
    Needs no internet.

.DESCRIPTION
    Before running: install WSL and Docker Desktop, start Docker Desktop, give
    this PC a static IP, and copy the transfer folder to an internal drive.
    Run in PowerShell as Administrator (needed for the firewall rule).

    The script never overwrites existing LMS data unless -ReplaceExistingData
    is given and confirmed.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File D:\OTC-transfer\OTC\scripts\offline-import.ps1 -ServerIP 192.168.29.88
#>
param(
    [Parameter(Mandatory = $true)][string]$ServerIP,
    [string]$TransferDir,          # default: the folder that holds the OTC folder this script is in
    [string]$ProjectDir = 'D:\OTC',
    [switch]$SkipFirewall,
    [switch]$ReplaceExistingData   # wipe LMS data already on this PC, e.g. after a failed import
)

$ErrorActionPreference = 'Stop'
$Services = 'proxy', 'web', 'php', 'cron', 'redis', 'db'
$HelperImage = 'nginx:1.27-alpine'

function Write-Step($text) { Write-Host "`n==> $text" -ForegroundColor Cyan }

# See offline-export.ps1 for why 'Continue' is needed.
function Invoke-Docker {
    $ErrorActionPreference = 'Continue'
    & docker @args
    if ($LASTEXITCODE -ne 0) { throw "docker $($args[0]) $($args[1]) failed (exit code $LASTEXITCODE)." }
}

# Regex edit that keeps every other byte (encoding, line endings) unchanged.
function Edit-File($path, $pattern, $replacement) {
    $latin1 = [Text.Encoding]::GetEncoding(28591)
    $old = [IO.File]::ReadAllText($path, $latin1)
    if ($old -notmatch $pattern) { throw "Could not find the address to change in $path. Edit it by hand." }
    [IO.File]::WriteAllText($path, ($old -replace $pattern, $replacement), $latin1)
    Write-Host "  Updated $path"
}

function Get-Network($ip, $prefix) {
    $bytes = ([Net.IPAddress]$ip).GetAddressBytes()
    for ($i = 0; $i -lt 4; $i++) {
        $bits = [Math]::Max(0, [Math]::Min(8, $prefix - 8 * $i))
        $bytes[$i] = $bytes[$i] -band (256 - [Math]::Pow(2, 8 - $bits))
    }
    "$($bytes -join '.')/$prefix"
}

# Not a parameter default: $PSScriptRoot is empty there in PowerShell 5.1.
if (-not $TransferDir) { $TransferDir = Split-Path -Parent (Split-Path -Parent $PSScriptRoot) }
$TransferDir = [IO.Path]::GetFullPath($TransferDir).TrimEnd('\')
$ProjectDir = [IO.Path]::GetFullPath($ProjectDir).TrimEnd('\')

Write-Step 'Checking this PC'
if (-not $SkipFirewall) {
    $me = New-Object Security.Principal.WindowsPrincipal ([Security.Principal.WindowsIdentity]::GetCurrent())
    if (-not $me.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        throw 'Run this in PowerShell as Administrator, or add -SkipFirewall and open ports 80 and 443 yourself.'
    }
}
$drive = New-Object IO.DriveInfo ([IO.Path]::GetPathRoot($TransferDir))
if ($drive.DriveType -ne 'Fixed') { throw "Copy the transfer folder from $($drive.Name) to an internal drive, then run the script from there." }

$address = Get-NetIPAddress -AddressFamily IPv4 | Where-Object { $_.IPAddress -eq $ServerIP } | Select-Object -First 1
if (-not $address) { throw "This PC does not have the address $ServerIP. Set it as a static IP in Windows first." }
if ($address.PrefixOrigin -eq 'Dhcp') { Write-Warning "$ServerIP comes from the router (DHCP) and may change. Set it as static." }

try { Invoke-Docker info --format '{{.ServerVersion}}' | Out-Null }
catch { throw 'Docker is not running. Start Docker Desktop and wait until it says it is running.' }

Write-Step 'Verifying the transfer files'
if (-not (Test-Path "$TransferDir\manifest.json")) { throw "No manifest.json in $TransferDir. The export is missing or did not finish." }
$manifest = Get-Content "$TransferDir\manifest.json" -Raw | ConvertFrom-Json
foreach ($entry in $manifest.sha256.PSObject.Properties) {
    if ((Get-FileHash "$TransferDir\$($entry.Name)" -Algorithm SHA256).Hash -ne $entry.Value) {
        throw "$($entry.Name) is damaged. Copy the transfer folder again."
    }
    Write-Host "  OK $($entry.Name)"
}

$source = "$TransferDir\OTC"
$configFrom = if (Test-Path "$ProjectDir\docker-compose.yml") { $ProjectDir } else { $source }
$config = (Invoke-Docker compose --project-directory $configFrom config --format json | Out-String) | ConvertFrom-Json
$dbVolume = $config.volumes.dbdata.name
$dataVolume = $config.volumes.moodledata.name

Write-Step 'Loading Docker images'
Invoke-Docker load -i "$TransferDir\images.tar"

# Checked before any container is touched, so running this by mistake on the
# old server cannot disturb it.
$volumes = @(Invoke-Docker volume ls --format '{{.Name}}')
$occupied = @($dbVolume, $dataVolume | Where-Object {
    ($volumes -contains $_) -and
    (Invoke-Docker run --rm --pull never -v "${_}:/dst:ro" $HelperImage sh -c 'find /dst -mindepth 1 | head -n 1')
})
if ($occupied) {
    if (-not $ReplaceExistingData) {
        throw "This PC already has LMS data ($($occupied -join ', ')). Nothing was changed. If it is left over from a failed import, run again with -ReplaceExistingData."
    }
    Write-Warning "This permanently deletes the LMS database and uploads on this PC: $($occupied -join ', ')"
    if ((Read-Host 'Type DELETE to continue') -cne 'DELETE') { Write-Host 'Cancelled. Nothing was deleted.'; return }
    Invoke-Docker compose --project-directory $configFrom down
    foreach ($v in $occupied) {
        Invoke-Docker run --rm --pull never -v "${v}:/dst" $HelperImage find /dst -mindepth 1 -delete
    }
}

Write-Step 'Installing project files'
if ($configFrom -eq $ProjectDir) {
    Write-Host "  Using the files already in $ProjectDir"
} else {
    & robocopy $source $ProjectDir /E /R:2 /W:2 /NFL /NDL /NJH /NJS /NP
    if ($LASTEXITCODE -ge 8) { throw "Copying project files failed (robocopy code $LASTEXITCODE)." }
}

Write-Step "Setting the server address to $ServerIP"
$ip = '\d{1,3}(?:\.\d{1,3}){3}'
$network = Get-Network $ServerIP $address.PrefixLength
Edit-File "$ProjectDir\docker-compose.yml" "(- `")(?!127\.0\.0\.1:)$ip(:\d+:(?:80|443)`")" "`${1}$ServerIP`${2}"
# The LAN range is the allow line directly after 127.0.0.1.
Edit-File "$ProjectDir\docker\proxy\proxy.conf" "(allow 127\.0\.0\.1;\s+allow )$ip/\d+(;\s+allow 192\.168\.65\.0/24;)" "`${1}$network`${2}"
foreach ($f in 'setup-other-laptop.bat', 'setup-client-domain.bat') {
    Edit-File "$ProjectDir\scripts\$f" "(set SERVER_IP=)$ip" "`${1}$ServerIP"
}
Edit-File "$ProjectDir\client-setup\setup-other-laptop.bat" "(set `"SERVER_IP=)$ip" "`${1}$ServerIP"
Edit-File "$ProjectDir\scripts\setup-hosts.bat" "(echo )(?!127\.0\.0\.1)$ip(\s+lms\.)" "`${1}$ServerIP`${2}"

Write-Step 'Restoring the database and uploads'
$compose = 'compose', '--project-directory', $ProjectDir
Invoke-Docker @compose create --no-build --pull never @Services
Invoke-Docker run --rm --pull never -v "${dbVolume}:/dst" -v "${TransferDir}:/in:ro" $HelperImage tar xzf /in/dbdata.tar.gz -C /dst
Invoke-Docker run --rm --pull never -v "${dataVolume}:/dst" -v "${TransferDir}:/in:ro" $HelperImage tar xzf /in/moodledata.tar.gz -C /dst
$fileCount = [int](Invoke-Docker run --rm --pull never -v "${dataVolume}:/dst:ro" $HelperImage sh -c 'find /dst -type f | wc -l' | Out-String).Trim()

Write-Step 'Starting the site'
Invoke-Docker @compose up -d --no-build --pull never @Services

if (-not $SkipFirewall) {
    Write-Step 'Opening the firewall'
    if (Get-NetFirewallRule -DisplayName 'LMS Web' -ErrorAction SilentlyContinue) {
        Write-Host '  Rule already exists'
    } else {
        New-NetFirewallRule -DisplayName 'LMS Web' -Direction Inbound -Protocol TCP -LocalPort 80, 443 -Action Allow | Out-Null
    }
}

Write-Step 'Checking the result'
$sql = 'select (select count(*) from mdl_user), (select count(*) from mdl_course)'
$counts = (Invoke-Docker @compose exec -T db sh -c "MYSQL_PWD=`$MYSQL_ROOT_PASSWORD mysql -N -uroot -D `$MYSQL_DATABASE -e '$sql'" | Out-String).Trim() -split '\s+'
$problems = @()
if ([int]$counts[0] -ne $manifest.users) { $problems += "Users: expected $($manifest.users), found $($counts[0])" }
if ([int]$counts[1] -ne $manifest.courses) { $problems += "Courses: expected $($manifest.courses), found $($counts[1])" }
if ($fileCount -ne $manifest.moodledataFiles) { $problems += "Uploaded files: expected $($manifest.moodledataFiles), found $fileCount" }

$config = (Invoke-Docker @compose config --format json | Out-String) | ConvertFrom-Json
$port = ($config.services.proxy.ports | Where-Object { $_.target -eq 443 -and $_.host_ip -eq $ServerIP } | Select-Object -First 1).published
$status = ''
for ($try = 0; $try -lt 15 -and $status -ne '200'; $try++) {
    if ($try) { Start-Sleep -Seconds 2 }
    # -k: the certificate is not trusted on this PC until setup-hosts.bat has run.
    $status = & curl.exe -sk --max-time 5 -o NUL -w '%{http_code}' "https://${ServerIP}:$port/login.html"
}
if ($status -ne '200') { $problems += "The login page did not open (HTTP $status). See: docker compose --project-directory $ProjectDir logs proxy" }

if ($problems) {
    $problems | ForEach-Object { Write-Host "  PROBLEM: $_" -ForegroundColor Red }
    throw 'The import finished with problems. Keep the old server.'
}

Write-Host "`nImport complete. The site is running from $ProjectDir." -ForegroundColor Green
Write-Host "  Users: $($counts[0])   Courses: $($counts[1])   Uploaded files: $fileCount"
Write-Host "`nNext:"
Write-Host "  1. On this PC, run $ProjectDir\scripts\setup-hosts.bat"
Write-Host '  2. On each client PC, copy the client-setup folder and run setup-other-laptop.bat in it'
Write-Host '  3. Open https://lms.dronacharya.com/login.html'
if ($ServerIP -ne '192.168.29.88') {
    Write-Host '  Note: use the domain name, not the IP. The certificate only covers the IP 192.168.29.88.' -ForegroundColor Yellow
}
$global:LASTEXITCODE = 0
