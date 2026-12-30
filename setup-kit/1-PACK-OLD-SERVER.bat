@echo off
title LMS setup 1 of 3 - Pack the old server
echo ============================================================
echo   STEP 1 OF 3 - PACK THE OLD SERVER
echo   Run this on the CURRENT server PC.
echo ============================================================
echo.
set "OUT=%~d0\OTC-transfer"
set "EXTRA="
if not exist "%OUT%\images.tar" goto run
echo A packed copy already exists in %OUT%.
choice /c YN /m "Replace it with a fresh copy"
if errorlevel 2 goto end
set "EXTRA=-Overwrite"

:run
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0..\scripts\offline-export.ps1" -Destination "%OUT%" %EXTRA%
if errorlevel 1 goto failed
if not exist "%OUT%\manifest.json" goto end
if not exist "%OUT%\installers" mkdir "%OUT%\installers"
echo.
echo Put the two downloaded installers into the "installers" folder,
echo then copy the whole OTC-transfer folder to your USB drive.
explorer "%OUT%"
goto end

:failed
echo.
echo *** THIS STEP DID NOT FINISH. ***
echo Read the message above, then see "If something goes wrong" in the guide.

:end
echo.
pause
