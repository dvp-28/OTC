@echo off
:: ============================================================================
:: Dronacharya LMS - Client Laptop & PC Setup Script
:: Officers Training College, AMC Centre & College, Lucknow
:: Run this script on ANY client laptop or PC connected to the local Wi-Fi / LAN
:: ============================================================================

net session >nul 2>&1
if %errorlevel% neq 0 (
    echo [INFO] Requesting Administrator privileges...
    powershell -Command "Start-Process '%~f0' -Verb RunAs"
    exit /b
)

set SERVER_IP=192.168.29.88
set DOMAIN=lms.dronacharya.com
set HOSTS_FILE=%WINDIR%\System32\drivers\etc\hosts
set TEMP_HOSTS=%TEMP%\hosts_lms_clean.tmp

echo ========================================================
echo   DRONACHARYA LMS - CLIENT SETUP
echo   Server IP: %SERVER_IP%
echo   Domain:    %DOMAIN%
echo ========================================================
echo.

:: 1. Clean out ANY old/conflicting entries for lms.dronacharya.com
echo [1/3] Updating Windows hosts file...
if exist "%HOSTS_FILE%" (
    findstr /v /i "%DOMAIN%" "%HOSTS_FILE%" > "%TEMP_HOSTS%" 2>nul
    echo %SERVER_IP%   %DOMAIN%>>"%TEMP_HOSTS%"
    copy /y "%TEMP_HOSTS%" "%HOSTS_FILE%" >nul
    del "%TEMP_HOSTS%" >nul 2>&1
    echo [OK] Successfully mapped %DOMAIN% to %SERVER_IP% in %HOSTS_FILE%
) else (
    echo [ERROR] Hosts file not found at %HOSTS_FILE%
)

:: 2. Install Root CA into Windows Trusted Root store
echo.
echo [2/3] Installing Root CA Certificate...
set CA_FOUND=0

if exist "%~dp0ca.crt" (
    certutil -addstore -f "Root" "%~dp0ca.crt" >nul 2>&1
    if %errorlevel% equ 0 (
        echo [OK] Installed %~dp0ca.crt into Trusted Root Certification Authorities.
        set CA_FOUND=1
    )
)

if exist "%~dp0..\certs\ca.crt" (
    certutil -addstore -f "Root" "%~dp0..\certs\ca.crt" >nul 2>&1
    if %errorlevel% equ 0 (
        echo [OK] Installed ..\certs\ca.crt into Trusted Root Certification Authorities.
        set CA_FOUND=1
    )
)

if %CA_FOUND% equ 0 (
    echo [WARNING] ca.crt was not found in the same folder as this script!
    echo           Please ensure 'ca.crt' is copied alongside this batch file.
)

:: 3. Flush DNS resolver cache
echo.
echo [3/3] Flushing DNS cache...
ipconfig /flushdns >nul
echo [OK] DNS cache flushed successfully.

echo.
echo ========================================================
echo   SETUP COMPLETED!
echo.
echo   Next Steps:
echo   1. Fully CLOSE and REOPEN your browser (Chrome/Edge).
echo   2. Open: https://%DOMAIN%/login.html
echo      (Or:   https://%SERVER_IP%/login.html)
echo ========================================================
echo.
pause
