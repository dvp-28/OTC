@echo off
title LMS setup 3 of 3 - Install on the new PC
net session >nul 2>&1
if %errorlevel% neq 0 (
    powershell -NoProfile -Command "Start-Process -FilePath '%~f0' -Verb RunAs"
    exit /b
)
echo ============================================================
echo   STEP 3 OF 3 - INSTALL THE LMS
echo   Run this on the NEW server PC. Docker Desktop must be running.
echo ============================================================
echo.
set "PROJECT=%~d0\OTC"
set "SERVERIP="
rem Suggest the address of the network cable, or of the Wi-Fi if there is none.
for /f %%A in ('powershell -NoProfile -Command "Get-NetIPConfiguration | Where-Object { $_.IPv4DefaultGateway -and $_.NetAdapter.Status -eq 'Up' } | Sort-Object { $_.NetAdapter.PhysicalMediaType -ne '802.3' } | Select-Object -First 1 | ForEach-Object { $_.IPv4Address[0].IPAddress }"') do set "SERVERIP=%%A"
echo Enter the fixed address you gave this PC.
if defined SERVERIP echo Its address now is %SERVERIP%. Press Enter to use it, or type another.
set /p "SERVERIP=Address: "
echo.
set "EXTRA="
choice /c YN /m "Are you repeating this step because an earlier try failed"
if errorlevel 2 goto run
set "EXTRA=-ReplaceExistingData"

:run
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0..\scripts\offline-import.ps1" -ServerIP "%SERVERIP%" -ProjectDir "%PROJECT%" %EXTRA%
if errorlevel 1 goto failed
if not exist "%PROJECT%\client-setup\setup-other-laptop.bat" goto end

echo.
echo Setting up the website name on this PC...
call "%PROJECT%\scripts\setup-hosts.bat"
echo.
echo ALL DONE. The folder that opens now, "client-setup", is for the other PCs.
explorer "%PROJECT%\client-setup"
start "" "https://lms.dronacharya.com/login.html"
goto end

:failed
echo.
echo *** THIS STEP DID NOT FINISH. ***
echo Read the message above, then see "If something goes wrong" in the guide.

:end
echo.
pause
