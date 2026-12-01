@echo off
:: ============================================================================
:: Dronacharya LMS - Server Firewall Configuration Script
:: Run this ON THE SERVER PC ONCE as Administrator
:: Opens TCP ports 80 & 443 in Windows Defender Firewall
:: ============================================================================

net session >nul 2>&1
if %errorlevel% neq 0 (
    echo [INFO] Requesting Administrator privileges...
    powershell -Command "Start-Process '%~f0' -Verb RunAs"
    exit /b
)

echo ========================================================
echo   DRONACHARYA LMS - SERVER FIREWALL SETUP
echo ========================================================
echo.

echo Adding Inbound Rule for HTTPS (Port 443)...
powershell -Command "New-NetFirewallRule -DisplayName 'LMS HTTPS' -Direction Inbound -Protocol TCP -LocalPort 443 -Action Allow -Profile Any -Force" >nul 2>&1
if %errorlevel% equ 0 (
    echo [OK] Port 443 (HTTPS) inbound allowed.
) else (
    echo [ERROR] Failed to add port 443 firewall rule.
)

echo.
echo Adding Inbound Rule for HTTP (Port 80)...
powershell -Command "New-NetFirewallRule -DisplayName 'LMS HTTP' -Direction Inbound -Protocol TCP -LocalPort 80 -Action Allow -Profile Any -Force" >nul 2>&1
if %errorlevel% equ 0 (
    echo [OK] Port 80 (HTTP) inbound allowed.
) else (
    echo [ERROR] Failed to add port 80 firewall rule.
)

echo.
echo ========================================================
echo   SUCCESS: Windows Firewall is configured!
echo   Other laptops can now reach this server.
echo ========================================================
echo.
pause
