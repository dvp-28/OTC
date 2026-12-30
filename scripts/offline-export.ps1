<#
.SYNOPSIS
    Packs the whole LMS (Docker images, database, uploads, project files) into
    one folder that can be installed on another PC with no internet.

.DESCRIPTION
    Run on the CURRENT server PC. The site is offline while the data is copied
    (usually a minute or two) and is started again even if the copy fails.
    The output holds passwords, the TLS private key and user data: keep it on
    an encrypted drive.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File D:\OTC\scripts\offline-export.ps1
#>
param(
    [string]$Destination = 'D:\OTC-transfer',
    [string]$ProjectDir = (Split-Path -Parent $PSScriptRoot),
    [switch]$Overwrite,   # replace an earlier export in the same folder
    [switch]$Yes          # do not ask before taking the site offline
)

$ErrorActionPreference = 'Stop'
$Services = 'proxy', 'web', 'php', 'cron', 'redis', 'db'
$HelperImage = 'nginx:1.27-alpine'

function Write-Step($text) { Write-Host "`n==> $text" -ForegroundColor Cyan }

# Runs docker and stops the script on failure. 'Continue' is needed because
# PowerShell 5.1 can treat docker's normal stderr progress as an error.
function Invoke-Docker {
    $ErrorActionPreference = 'Continue'
    & docker @args
    if ($LASTEXITCODE -ne 0) { throw "docker $($args[0]) $($args[1]) failed (exit code $LASTEXITCODE)." }
}

$ProjectDir = [IO.Path]::GetFullPath($ProjectDir).TrimEnd('\')
$Destination = [IO.Path]::GetFullPath($Destination).TrimEnd('\')

Write-Step 'Checking'
if (-not (Test-Path "$ProjectDir\docker-compose.yml")) { throw "No docker-compose.yml in $ProjectDir." }
foreach ($f in '.env', 'certs\ekalavya.crt', 'certs\ekalavya.key') {
    if (-not (Test-Path "$ProjectDir\$f")) { throw "Missing $ProjectDir\$f - the new PC cannot run without it." }
}
if ("$Destination\".StartsWith("$ProjectDir\", [StringComparison]::OrdinalIgnoreCase)) {
    throw 'The destination must be outside the project folder.'
}
$drive = New-Object IO.DriveInfo ([IO.Path]::GetPathRoot($Destination))
if ($drive.DriveType -ne 'Fixed') { throw 'Export to an internal drive first, then copy the folder to USB. Docker may not be able to write to removable drives.' }
if ($drive.AvailableFreeSpace -lt 5GB) { throw "Less than 5 GB free on $($drive.Name)." }

$archives = 'images.tar', 'dbdata.tar.gz', 'moodledata.tar.gz', 'manifest.json'
$existing = $archives | Where-Object { Test-Path "$Destination\$_" }
if ($existing -and -not $Overwrite) { throw "$Destination already holds an export. Use another -Destination, or add -Overwrite." }

Invoke-Docker info --format '{{.ServerVersion}}' | Out-Null
$compose = 'compose', '--project-directory', $ProjectDir
$config = (Invoke-Docker @compose config --format json | Out-String) | ConvertFrom-Json
$dbVolume = $config.volumes.dbdata.name
$dataVolume = $config.volumes.moodledata.name
foreach ($v in $dbVolume, $dataVolume) { Invoke-Docker volume inspect $v | Out-Null }

# Services that are built locally have no image name in the file; compose uses project-service.
$images = @($Services | ForEach-Object {
    $img = $config.services.$_.image
    if ($img) { $img } else { "$($config.name)-${_}:latest" }
} | Select-Object -Unique)

$running = @(Invoke-Docker @compose ps --services --status running)
if ($running -notcontains 'db') { throw 'The database is not running. Start the site first so it can be checked and closed cleanly.' }

if (-not $Yes) {
    $answer = Read-Host 'The site will be OFFLINE for a minute or two. Type YES to continue'
    if ($answer -cne 'YES') { Write-Host 'Cancelled. Nothing was changed.'; return }
}

New-Item -ItemType Directory -Force $Destination | Out-Null
# An unfinished export must never look complete.
if (Test-Path "$Destination\manifest.json") { Remove-Item "$Destination\manifest.json" }

Write-Step "Saving Docker images (site still online): $($images -join ', ')"
Invoke-Docker save --platform linux/amd64 -o "$Destination\images.tar" @images

Write-Step 'Counting records'
$sql = 'select (select count(*) from mdl_user), (select count(*) from mdl_course)'
$counts = (Invoke-Docker @compose exec -T db sh -c "MYSQL_PWD=`$MYSQL_ROOT_PASSWORD mysql -N -uroot -D `$MYSQL_DATABASE -e '$sql'" | Out-String).Trim() -split '\s+'

Write-Step 'Stopping the site and copying its data'
try {
    # Only the database needs a long, clean shutdown; cron ignores the stop signal.
    Invoke-Docker @compose stop -t 10 proxy web php cron redis
    Invoke-Docker @compose stop -t 120 db
    $dbId = (Invoke-Docker @compose ps -a -q db | Out-String).Trim()
    $exit = (Invoke-Docker inspect --format '{{.State.ExitCode}}' $dbId | Out-String).Trim()
    if ($exit -ne '0') { throw "The database did not shut down cleanly (exit code $exit), so its copy would be unsafe. Run the export again." }

    Invoke-Docker run --rm --pull never -v "${dbVolume}:/src:ro" -v "${Destination}:/out" $HelperImage tar czf /out/dbdata.tar.gz -C /src .
    Invoke-Docker run --rm --pull never -v "${dataVolume}:/src:ro" -v "${Destination}:/out" $HelperImage tar czf /out/moodledata.tar.gz -C /src .
    $fileCount = (Invoke-Docker run --rm --pull never -v "${dataVolume}:/src:ro" $HelperImage sh -c 'find /src -type f | wc -l' | Out-String).Trim()
}
finally {
    Write-Step 'Starting the site again'
    Invoke-Docker @compose start @running
}

Write-Step 'Copying project files'
& robocopy $ProjectDir "$Destination\OTC" /E /XD "$ProjectDir\scratch" /R:2 /W:2 /NFL /NDL /NJH /NP
if ($LASTEXITCODE -ge 8) { throw "Copying project files failed (robocopy code $LASTEXITCODE)." }

Write-Step 'Writing checksums'
$hashes = [ordered]@{}
foreach ($f in 'images.tar', 'dbdata.tar.gz', 'moodledata.tar.gz') {
    $hashes[$f] = (Get-FileHash "$Destination\$f" -Algorithm SHA256).Hash
}
[ordered]@{
    created         = (Get-Date).ToString('s')
    users           = [int]$counts[0]
    courses         = [int]$counts[1]
    moodledataFiles = [int]$fileCount
    sha256          = $hashes
} | ConvertTo-Json | Out-File "$Destination\manifest.json" -Encoding ascii

Write-Host "`nExport complete: $Destination" -ForegroundColor Green
Write-Host "  Users: $($counts[0])   Courses: $($counts[1])   Uploaded files: $fileCount"
Write-Host '  Copy this folder and the WSL and Docker Desktop installers to an encrypted USB drive.'
$global:LASTEXITCODE = 0
