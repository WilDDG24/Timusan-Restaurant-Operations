$ErrorActionPreference = "Continue"
Set-Location $PSScriptRoot

$logDir = Join-Path $PSScriptRoot "logs"
if (-not (Test-Path $logDir)) {
    New-Item -ItemType Directory -Path $logDir | Out-Null
}

$pidFile = Join-Path $logDir "ml_service.pid"
$logFile = Join-Path $logDir "ml_service.log"
$stopFile = Join-Path $logDir "STOP"
$pythonExe = Join-Path $PSScriptRoot ".venv\Scripts\python.exe"
$appScript = Join-Path $PSScriptRoot "app.py"

$PID | Out-File -FilePath $pidFile -Encoding ascii -Force

$listening = Get-NetTCPConnection -LocalPort 5000 -State Listen -ErrorAction SilentlyContinue
if ($listening) {
    "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') Port 5000 is already listening; exiting supervisor." | Out-File -FilePath $logFile -Append -Encoding utf8
    exit 0
}

while (-not (Test-Path $stopFile)) {
    "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') Starting Timusan ML service..." | Out-File -FilePath $logFile -Append -Encoding utf8
    & $pythonExe $appScript *>> $logFile
    if (Test-Path $stopFile) {
        break
    }
    "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') ML service exited; restarting in 5 seconds..." | Out-File -FilePath $logFile -Append -Encoding utf8
    Start-Sleep -Seconds 5
}
