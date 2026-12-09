@echo off
schtasks /Create /TN "TimusanMLService" /TR "\"%~dp0start_ml_background.bat\"" /SC ONLOGON /RL LIMITED /F
echo To remove later: schtasks /Delete /TN "TimusanMLService" /F
