@echo off
:: Batch script to add lms.dronacharya.com to Windows hosts file
:: Must be run as Administrator

net session >nul 2>&1
if %errorlevel% neq 0 (
    echo Requesting Administrator privileges...
    powershell -Command "Start-Process '%~f0' -Verb RunAs"
    exit /b
)

echo Adding Root CA to Windows Trusted Root store...
if exist "%~dp0..\certs\ca.crt" certutil -addstore -f "Root" "%~dp0..\certs\ca.crt"
if exist "%~dp0ca.crt" certutil -addstore -f "Root" "%~dp0ca.crt"
if exist "%~dp0..\certs\ekalavya.crt" certutil -addstore -f "Root" "%~dp0..\certs\ekalavya.crt"

echo Adding lms.dronacharya.com to C:\Windows\System32\drivers\etc\hosts...
findstr /i "lms.dronacharya.com" "%WINDIR%\System32\drivers\etc\hosts" >nul 2>&1
if %errorlevel% equ 0 (
    echo lms.dronacharya.com is already mapped in hosts file.
) else (
    echo 127.0.0.1       lms.dronacharya.com>>"%WINDIR%\System32\drivers\etc\hosts"
    echo 192.168.29.88   lms.dronacharya.com>>"%WINDIR%\System32\drivers\etc\hosts"
    echo Successfully added lms.dronacharya.com to hosts file!
)

ipconfig /flushdns
echo Done!
pause
