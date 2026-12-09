@echo off
cd /d "%~dp0"
if not exist logs mkdir logs
if exist logs\STOP del logs\STOP
start "" powershell -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File "%~dp0run_ml_service.ps1"
echo Timusan ML service starting in background.
echo Check health at: http://127.0.0.1:5000/health
