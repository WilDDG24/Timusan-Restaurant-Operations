@echo off
cd /d "%~dp0"
if not exist logs mkdir logs
echo stop > logs\STOP
if exist logs\ml_service.pid (
  set /p ML_PID=<logs\ml_service.pid
  taskkill /PID %ML_PID% /T /F >nul 2>&1
  del logs\ml_service.pid
)
echo Timusan ML service stopped.
