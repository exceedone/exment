<#
Install Meilisearch and set up Exment for it, on Windows Server (IIS and others).
Run PowerShell as Administrator, in the folder of Exment:

    cd C:\inetpub\exment
    powershell -ExecutionPolicy Bypass -File vendor\exceedone\exment\resources\meilisearch\install-meilisearch.ps1

It does, and can be run again (what is there is kept):
  1. Meilisearch: C:\meilisearch\meilisearch.exe (the download checked against its sha256), a new
     master key in C:\meilisearch\config.toml (Administrators and SYSTEM only), and the task
     "Meilisearch" (127.0.0.1:7700 only). Another version of Meilisearch there (an upgrade, e.g.
     from v1.10.3): its data folder C:\meilisearch\data.ms is moved aside (data.ms.v<old version>.<date>,
     not deleted) and the index is built again in step 2. The database of a version older than
     1.12 cannot be upgraded in place, and the index of Exment is made from the data of Exment.
  2. Exment: php artisan exment:meili-setup (.env, tables, system settings, index)
  3. the queue worker as the task "ExmentMeiliWorker"
  4. the scheduler as the task "ExmentScheduler" (php artisan schedule:run every minute)

Nothing else to download: Meilisearch and the queue worker are tasks of the Task Scheduler of
Windows, run as SYSTEM when Windows starts and started again within a minute when they stop.
Services that an older version of this script made with NSSM are removed first.
#>
param(
    [string]$ExmentDir = (Get-Location).Path,
    [string]$Php = '',
    [string]$Version = 'v1.60.1',
    # the sha256 of meilisearch-windows-amd64.exe of -Version (from a source you trust); needed for
    # a version other than the default
    [string]$Sha256 = '',
    [string]$InstallDir = 'C:\meilisearch',
    [string]$Index = '',
    [switch]$NoScheduler,
    [switch]$NoDefenderExclusion,
    # not used any more (the tasks of Windows replace NSSM); accepted so that old commands still run
    [string]$Nssm = ''
)
$ErrorActionPreference = 'Stop'

function Say($text) { Write-Host ''; Write-Host "== $text" -ForegroundColor Cyan }
function Fail($text) { Write-Host "ERROR: $text" -ForegroundColor Red; exit 1 }

# the sha256 of the binary of the default version (from the release of Meilisearch on GitHub):
# the download is checked against it, and refused when it differs
$DefaultVersion = 'v1.60.1'
$DefaultSha256 = '86ce09b09df50a0705bf4872c7c09e554122af1f2b9d0ff3ccbd92370ae6e2b3'
if (-not $Sha256) {
    if ($Version -ne $DefaultVersion) { Fail "Meilisearch $Version is not the default ($DefaultVersion): give its sha256 with -Sha256." }
    $Sha256 = $DefaultSha256
}
if ($Sha256 -notmatch '^[0-9a-fA-F]{64}$') { Fail '-Sha256 is not a sha256 (64 hexadecimal characters).' }

$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { Fail 'run PowerShell as Administrator (it registers tasks that run as SYSTEM).' }
$ExmentDir = (Resolve-Path $ExmentDir).Path
if (-not (Test-Path (Join-Path $ExmentDir 'artisan'))) { Fail "no artisan in $ExmentDir : run it in the folder of Exment, or give -ExmentDir." }

if (-not $Php) { $cmd = Get-Command php -ErrorAction SilentlyContinue; if ($cmd) { $Php = $cmd.Source } }
if (-not $Php -or -not (Test-Path $Php)) { Fail 'no php: give -Php C:\php\php.exe (the one IIS uses).' }

# A service an older version of this script made with NSSM: stopped and removed, so that the
# program does not run twice (the task takes its place).
function Remove-OldService($name) {
    if (Get-Service $name -ErrorAction SilentlyContinue) {
        Write-Host "removing the old service $name (now a task)"
        & sc.exe stop $name | Out-Null
        Start-Sleep -Seconds 2
        & sc.exe delete $name | Out-Null
    }
}

# A task that keeps a program running: as SYSTEM, when Windows starts and every minute (a run is
# not started while one is running), no time limit.
function Register-KeepRunning($name, $exe, $arguments, $dir) {
    if (Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue) {
        Stop-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue
        Unregister-ScheduledTask -TaskName $name -Confirm:$false
    }
    $action = New-ScheduledTaskAction -Execute $exe -Argument $arguments -WorkingDirectory $dir
    $atStart = New-ScheduledTaskTrigger -AtStartup
    $everyMinute = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 1)
    $settings = New-ScheduledTaskSettingsSet -ExecutionTimeLimit ([TimeSpan]::Zero) -MultipleInstances IgnoreNew -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
    $who = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    Register-ScheduledTask -TaskName $name -Action $action -Trigger @($atStart, $everyMinute) -Settings $settings -Principal $who -Force | Out-Null
    Start-ScheduledTask -TaskName $name
}

# Stop a task and the program it runs (Stop-ScheduledTask ends the run).
function Stop-KeepRunning($name) {
    if (Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue) {
        Stop-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue
    }
}

Write-Host "Exment: $ExmentDir ($Php)"

# ---------------------------------------------------------------- 1. Meilisearch
Say "1/4 Meilisearch $Version"
Remove-OldService 'Meilisearch'
New-Item -ItemType Directory -Force $InstallDir | Out-Null
$exe = Join-Path $InstallDir 'meilisearch.exe'
$have = ''
if (Test-Path $exe) { try { $have = [string](& $exe --version) } catch { $have = '' } }
if ($have -match [regex]::Escape($Version.TrimStart('v'))) {
    Write-Host 'already installed'
} else {
    Stop-KeepRunning 'Meilisearch'
    Get-Process meilisearch -ErrorAction SilentlyContinue | Stop-Process -Force
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    $tmp = Join-Path $InstallDir 'meilisearch.download'
    Invoke-WebRequest -UseBasicParsing -Uri "https://github.com/meilisearch/meilisearch/releases/download/$Version/meilisearch-windows-amd64.exe" -OutFile $tmp
    $got = (Get-FileHash -Algorithm SHA256 $tmp).Hash.ToLowerInvariant()
    if ($got -ne $Sha256.ToLowerInvariant()) {
        Remove-Item -Force $tmp
        Fail "the download of Meilisearch does not have the expected sha256 (got $got): not installed."
    }
    Write-Host "sha256 checked: $got"
    # the data of another version does not open with this one: moved aside, the index is built again
    $oldData = Join-Path $InstallDir 'data.ms'
    if ((Test-Path $exe) -and (Test-Path $oldData)) {
        $oldVersion = if ($have -match '(\d+\.\d+\.\d+)') { $Matches[1] } else { 'old' }
        $moved = "data.ms.v$oldVersion." + (Get-Date -Format 'yyyyMMddHHmmss')
        Rename-Item -Path $oldData -NewName $moved
        Write-Host "upgrade from Meilisearch $oldVersion : its data moved to $(Join-Path $InstallDir $moved) (delete it when the search works)"
    }
    Move-Item -Force $tmp $exe
    & $exe --version
}

# the master key: kept from config.toml, or from master-key.txt of an older version of this script
$config = Join-Path $InstallDir 'config.toml'
$oldKeyFile = Join-Path $InstallDir 'master-key.txt'
$key = ''
if (Test-Path $config) {
    $line = Get-Content $config | Where-Object { $_ -match '^\s*master_key\s*=' } | Select-Object -First 1
    if ($line) { $key = ($line -replace '^\s*master_key\s*=\s*', '').Trim().Trim('"') }
}
if (-not $key -and (Test-Path $oldKeyFile)) { $key = (Get-Content $oldKeyFile -Raw).Trim() }
if ($key) {
    Write-Host "keeping the master key"
} else {
    $bytes = New-Object byte[] 16
    [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
    $key = -join ($bytes | ForEach-Object { $_.ToString('x2') })
    Write-Host "made a new master key in $config"
}
$data = Join-Path $InstallDir 'data.ms'
# the key in a file, not on the command line of the task (which others can read)
$toml = @(
    "db_path = `"$($data -replace '\\', '/')`"",
    'http_addr = "127.0.0.1:7700"',
    'env = "production"',
    "master_key = `"$key`"",
    'no_analytics = true'
)
Set-Content -Path $config -Value $toml -Encoding ASCII
# the key and the index: Administrators and SYSTEM only
& icacls $config /inheritance:r /grant:r '*S-1-5-32-544:F' '*S-1-5-18:F' | Out-Null
# the key of an older version of this script is in config.toml now: its own file goes
if (Test-Path $oldKeyFile) { Remove-Item -Force $oldKeyFile; Write-Host "removed $oldKeyFile (the key is in config.toml now)" }

Register-KeepRunning 'Meilisearch' $exe "--config-file-path `"$config`"" $InstallDir

if (-not $NoDefenderExclusion) {
    try { Add-MpPreference -ExclusionPath $data -ErrorAction Stop } catch { Write-Host "(could not exclude $data from Windows Defender: $($_.Exception.Message))" }
}

$host_ = 'http://127.0.0.1:7700'
$up = $false
for ($i = 0; $i -lt 30 -and -not $up; $i++) {
    try { $up = ((Invoke-RestMethod "$host_/health" -TimeoutSec 2).status -eq 'available') } catch { Start-Sleep -Seconds 1 }
}
if (-not $up) { Fail "Meilisearch did not start: see the task Meilisearch (Task Scheduler) and $InstallDir" }
Write-Host "running on $host_"

# ---------------------------------------------------------------- 2. Exment
Say '2/4 Exment (php artisan exment:meili-setup)'
Push-Location $ExmentDir
try {
    if (-not (Test-Path 'vendor\meilisearch\meilisearch-php')) {
        if (-not (Get-Command composer -ErrorAction SilentlyContinue)) { Fail 'meilisearch/meilisearch-php is not installed and there is no composer: run "composer require meilisearch/meilisearch-php" here.' }
        & composer require meilisearch/meilisearch-php --no-interaction
        if ($LASTEXITCODE -ne 0) { Fail 'composer require failed.' }
    }
    $env:MEILI_MASTER_KEY = $key
    $setupArgs = @('artisan', 'exment:meili-setup', "--host=$host_", '--no-interaction')
    if ($Index) { $setupArgs += "--index=$Index" }
    & $Php @setupArgs
    $code = $LASTEXITCODE
    Remove-Item Env:\MEILI_MASTER_KEY
    if ($code -ne 0) { Fail 'exment:meili-setup failed (see above).' }
} finally { Pop-Location }

# ---------------------------------------------------------------- 3. queue worker
Say '3/4 Queue worker (ExmentMeiliWorker)'
Remove-OldService 'ExmentMeiliWorker'
function Get-EnvValue($name) {
    $line = Get-Content (Join-Path $ExmentDir '.env') | Where-Object { $_ -match "^$name=" } | Select-Object -Last 1
    if ($line) { return ($line -replace "^$name=", '').Trim('"', "'", ' ') }
    return ''
}
$sync = Get-EnvValue 'MEILISEARCH_SYNC_QUEUE'; if (-not $sync) { $sync = 'default' }
$reindex = Get-EnvValue 'MEILISEARCH_REINDEX_QUEUE'; if (-not $reindex) { $reindex = $sync }
# the changes of the rows first, then the rebuild of the index: a rebuild does not hold up a change
$queues = (@($sync, $reindex, 'default') | Select-Object -Unique) -join ','
# --max-time: it ends every hour (the code of Exment may have changed) and the task starts it again
Register-KeepRunning 'ExmentMeiliWorker' $Php "artisan queue:work --queue=$queues --max-time=3600 --tries=3" $ExmentDir
Start-Sleep -Seconds 3
if ((Get-ScheduledTask -TaskName ExmentMeiliWorker).State -ne 'Running') { Fail 'the worker did not start: see the task ExmentMeiliWorker (Task Scheduler).' }
Write-Host "running (queues: $queues)"

# ---------------------------------------------------------------- 4. scheduler
Say '4/4 Scheduler (ExmentScheduler)'
if ($NoScheduler) {
    Write-Host "skipped (-NoScheduler): run `"$Php $ExmentDir\artisan schedule:run`" every minute yourself"
} elseif (Get-ScheduledTask -TaskName ExmentScheduler -ErrorAction SilentlyContinue) {
    Write-Host 'already registered'
} else {
    & schtasks /create /tn ExmentScheduler /sc minute /mo 1 /ru SYSTEM /f /tr "`"$Php`" `"$ExmentDir\artisan`" schedule:run" | Out-Null
    if ($LASTEXITCODE -ne 0) { Fail 'schtasks /create failed.' }
    Write-Host 'registered'
}

Say 'Done'
Write-Host "Search with Meilisearch is on. Check it any time with: $Php artisan exment:meili-health --failed"
Write-Host "The master key is in $config (Administrators only). Do not open port 7700 to the Internet."
