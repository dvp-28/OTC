@echo off
:: ============================================================================
:: Dronacharya LMS - Client PC setup
:: Run once on every PC that opens the LMS. NOT on the server.
:: Keep ca.crt in the same folder as this file.
:: ============================================================================
title Dronacharya LMS - Client setup
net session >nul 2>&1
if %errorlevel% neq 0 (
    powershell -NoProfile -Command "Start-Process -FilePath '%~f0' -Verb RunAs"
    exit /b
)

set "SERVER_IP=192.168.0.181"
set "DOMAIN=lms.dronacharya.com"
set "HOSTS_FILE=%WINDIR%\System32\drivers\etc\hosts"

echo ========================================================
echo   DRONACHARYA LMS - CLIENT SETUP
echo   Server IP: %SERVER_IP%
echo   Website:   %DOMAIN%
echo ========================================================
echo.

echo [1/4] Saving the website name on this PC...
powershell -NoProfile -Command "$ErrorActionPreference='Stop'; $f=$env:HOSTS_FILE; $d=[regex]::Escape($env:DOMAIN); $keep=@(); if (Test-Path $f) { attrib -r $f; $keep=@([IO.File]::ReadAllLines($f) | Where-Object { $_ -notmatch $d }) }; [IO.File]::WriteAllLines($f, [string[]]($keep + ($env:SERVER_IP + '   ' + $env:DOMAIN)))"
if %errorlevel% neq 0 goto name_failed
ipconfig /flushdns >nul

echo [2/4] Checking the website name...
powershell -NoProfile -Command "try { if ([Net.Dns]::GetHostAddresses($env:DOMAIN).IPAddressToString -contains $env:SERVER_IP) { exit 0 } } catch {}; exit 1"
if %errorlevel% neq 0 goto name_failed

echo [3/4] Installing the LMS certificate...
if not exist "%~dp0ca.crt" goto cert_missing
certutil -addstore -f "Root" "%~dp0ca.crt" >nul 2>&1
if %errorlevel% neq 0 goto cert_failed

echo [4/4] Contacting the server...
powershell -NoProfile -Command "$c=New-Object Net.Sockets.TcpClient; try { if ($c.ConnectAsync($env:SERVER_IP,443).Wait(5000)) { exit 0 } } catch {}; exit 1"
if %errorlevel% neq 0 goto no_server

echo.
echo ========================================================
echo   SETUP COMPLETED - everything was checked and works.
echo.
echo   1. Close ALL browser windows, then open the browser again.
echo   2. Open: https://%DOMAIN%/login.html
echo ========================================================
goto end

:name_failed
echo.
echo *** PROBLEM: Windows did not save the website name. ***
echo Antivirus on this PC may be protecting the "hosts" file.
echo Allow this change in the antivirus, or pause it, and run this file again.
goto end

:cert_missing
echo.
echo *** PROBLEM: ca.crt is missing. ***
echo Copy the whole client-setup folder again, then run this file from it.
goto end

:cert_failed
echo.
echo *** PROBLEM: Windows did not accept the certificate. ***
echo Right-click this file, choose "Run as administrator" and try again.
goto end

:no_server
echo.
echo *** PROBLEM: This PC cannot reach the server at %SERVER_IP%. ***
echo The name and certificate are saved. Check that the server is on and that
echo this PC is on the same network, then run this file again.

:end
echo.
pause
