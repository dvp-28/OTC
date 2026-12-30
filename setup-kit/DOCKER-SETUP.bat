@echo off
:: ============================================================================
:: Dronacharya LMS - Docker setup for a SERVER PC (works without internet)
:: Client PCs do NOT need this. They only need client-setup.
::
:: Safe to run again: finished steps are skipped. If it asks for a restart,
:: restart Windows and run it once more.
::
:: Needs an "installers" folder with the WSL .msi and the Docker installer,
:: next to this file or in the OTC-transfer folder.
:: ============================================================================
title Dronacharya LMS - Docker setup (server PC only)
net session >nul 2>&1
if %errorlevel% neq 0 (
    powershell -NoProfile -Command "Start-Process -FilePath '%~f0' -Verb RunAs"
    exit /b
)

echo ========================================================
echo   DRONACHARYA LMS - DOCKER SETUP
echo   For the SERVER PC only. Do not run on client PCs.
echo ========================================================
echo.
set "INSTALLERS="
for %%D in ("%~dp0installers" "%~dp0..\installers" "%~dp0..\..\installers") do if not defined INSTALLERS if exist "%%~fD\" set "INSTALLERS=%%~fD"
set "RESTART="

echo [1/5] Checking that this PC can run Docker...
powershell -NoProfile -Command "if ((Get-CimInstance Win32_ComputerSystem).HypervisorPresent -or (Get-CimInstance Win32_Processor | Select-Object -First 1).VirtualizationFirmwareEnabled) { exit 0 }; exit 1"
if %errorlevel% neq 0 goto no_virtualization

echo [2/5] Windows features...
call :feature Microsoft-Windows-Subsystem-Linux
if errorlevel 1 goto feature_failed
call :feature VirtualMachinePlatform
if errorlevel 1 goto feature_failed

echo [3/5] WSL...
wsl --version >nul 2>&1
if %errorlevel% equ 0 (
    echo       Already installed.
    goto docker
)
set "WSL_MSI="
if defined INSTALLERS for %%F in ("%INSTALLERS%\wsl*.msi") do set "WSL_MSI=%%~fF"
if not defined WSL_MSI goto wsl_missing
echo       Installing, please wait...
msiexec /i "%WSL_MSI%" /passive /norestart
if %errorlevel% equ 3010 set "RESTART=1"
if %errorlevel% neq 0 if %errorlevel% neq 3010 goto wsl_failed

:docker
echo [4/5] Docker Desktop...
call :find_docker
if defined DOCKER_APP (
    echo       Already installed.
    goto after_install
)
set "DOCKER_EXE="
if defined INSTALLERS for %%F in ("%INSTALLERS%\Docker*Installer*.exe") do set "DOCKER_EXE=%%~fF"
if not defined DOCKER_EXE goto docker_missing
echo       Installing. This can take 5 to 10 minutes...
start /wait "" "%DOCKER_EXE%" install --quiet --backend=wsl-2
call :find_docker
if not defined DOCKER_APP goto docker_failed
rem Windows needs a fresh sign-in before a new Docker install can be used.
set "RESTART=1"

:after_install
if defined RESTART goto restart

echo [5/5] Starting Docker...
call :engine
if %errorlevel% equ 0 goto ready
rem Opened through Explorer so Docker does not run as administrator.
explorer "%DOCKER_APP%"
echo       If Docker shows an agreement, read and accept it.
echo       If it asks you to sign in, choose Skip.
echo       Waiting for Docker to be ready, up to 5 minutes...
set /a TRIES=0
:wait
call :engine
if %errorlevel% equ 0 goto ready
set /a TRIES+=1
if %TRIES% geq 60 goto not_started
ping -n 6 127.0.0.1 >nul
goto wait

:ready
echo.
echo ========================================================
echo   DOCKER SETUP COMPLETED - Docker is running.
echo.
echo   In Docker Desktop, open Settings, then General, and tick
echo   "Start Docker Desktop when you sign in to your computer".
echo.
echo   Next, to put the LMS on this PC, run
echo   3-INSTALL-ON-NEW-PC.bat from the OTC-transfer folder.
echo   Skip that if the LMS already runs on this PC.
echo ========================================================
goto end

:restart
echo.
echo ========================================================
echo   RESTART NEEDED
echo   Restart this PC, then run DOCKER-SETUP.bat again.
echo   It will continue from where it stopped.
echo ========================================================
goto end

:no_virtualization
echo.
echo *** PROBLEM: Virtualization is turned off on this PC. ***
echo Ask a technician to turn on "Intel VT-x" or "AMD-V / SVM" in the BIOS.
goto end

:feature_failed
echo.
echo *** PROBLEM: Windows could not turn on a needed feature. ***
echo Restart the PC and run this file again.
goto end

:wsl_missing
echo.
echo *** PROBLEM: The WSL installer was not found. ***
echo Put the file ending in x64.msi into the "installers" folder. Get it from:
echo https://github.com/microsoft/WSL/releases/latest
goto end

:wsl_failed
echo.
echo *** PROBLEM: WSL could not be installed. ***
echo Restart the PC and run this file again.
goto end

:docker_missing
echo.
echo *** PROBLEM: The Docker installer was not found. ***
echo Put "Docker Desktop Installer.exe" into the "installers" folder. Get it from:
echo https://www.docker.com/products/docker-desktop/  (Windows AMD64)
goto end

:docker_failed
echo.
echo *** PROBLEM: Docker could not be installed. ***
echo Double-click "Docker Desktop Installer.exe" to see the reason.
goto end

:not_started
echo.
echo *** PROBLEM: Docker did not start in time. ***
echo Look at the Docker Desktop window for a message. When it says
echo "Engine running", run this file again.

:end
echo.
pause
exit /b

:feature
powershell -NoProfile -Command "if ((Get-CimInstance Win32_OptionalFeature -Filter \"Name='%1'\").InstallState -eq 1) { exit 0 }; exit 1"
if %errorlevel% equ 0 (
    echo       %1 is already on.
    exit /b 0
)
dism /online /enable-feature /featurename:%1 /all /norestart
if %errorlevel% equ 0 exit /b 0
if %errorlevel% neq 3010 exit /b 1
set "RESTART=1"
exit /b 0

:find_docker
set "DOCKER_APP="
if exist "%LOCALAPPDATA%\Programs\DockerDesktop\Docker Desktop.exe" set "DOCKER_APP=%LOCALAPPDATA%\Programs\DockerDesktop\Docker Desktop.exe"
if exist "%ProgramFiles%\Docker\Docker\Docker Desktop.exe" set "DOCKER_APP=%ProgramFiles%\Docker\Docker\Docker Desktop.exe"
exit /b 0

:engine
set "DOCKER_CLI=docker"
if exist "%ProgramFiles%\Docker\Docker\resources\bin\docker.exe" set "DOCKER_CLI=%ProgramFiles%\Docker\Docker\resources\bin\docker.exe"
"%DOCKER_CLI%" info >nul 2>&1
exit /b %errorlevel%
