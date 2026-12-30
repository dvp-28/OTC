@echo off
title LMS - Server setup (run once, on the server PC only)
net session >nul 2>&1
if %errorlevel% neq 0 (
    powershell -NoProfile -Command "Start-Process -FilePath '%~f0' -Verb RunAs"
    exit /b
)
echo ============================================================
echo   LMS SERVER SETUP
echo   Run this once, on the SERVER PC only.
echo ============================================================
echo.
echo [1/2] Letting the other PCs reach the LMS (firewall)...
powershell -NoProfile -Command "$ErrorActionPreference='Stop'; if (-not (Get-NetFirewallRule -DisplayName 'LMS Web' -ErrorAction SilentlyContinue)) { New-NetFirewallRule -DisplayName 'LMS Web' -Direction Inbound -Protocol TCP -LocalPort 80,443 -Action Allow | Out-Null }"
if %errorlevel% neq 0 goto failed

echo [2/2] Stopping this PC from going to sleep while plugged in...
powercfg /change standby-timeout-ac 0
if %errorlevel% neq 0 goto failed
powercfg /change hibernate-timeout-ac 0

echo.
echo SERVER SETUP COMPLETED
goto end

:failed
echo.
echo *** THIS STEP DID NOT FINISH. ***
echo Take a photo of this window and send it to your technical contact.

:end
echo.
pause
