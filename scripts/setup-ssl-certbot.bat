@echo off
setlocal enabledelayedexpansion

:: ============================================================================
:: DRONACHARYA / EKALAVYA LMS - AUTOMATED CERTBOT SSL CERTIFICATE SETUP
:: Domain: lms.dronacharya.com
:: ============================================================================

set DOMAIN=lms.dronacharya.com
set EMAIL=admin@dronacharya.com

echo.
echo ============================================================================
echo   DRONACHARYA LMS - LET'S ENCRYPT SSL CERTIFICATE SETUP
echo ============================================================================
echo   Domain Name : %DOMAIN%
echo   Contact     : %EMAIL%
echo ============================================================================
echo.

:: Ensure directories exist
if not exist "%~dp0..\certbot\conf" mkdir "%~dp0..\certbot\conf"
if not exist "%~dp0..\certbot\www" mkdir "%~dp0..\certbot\www"

echo Choose how you want to verify ownership of %DOMAIN%:
echo.
echo   [1] Standard HTTP Verification (Recommended)
echo       * Requires port 80 on your router/firewall forwarded to this server.
echo       * DNS for %DOMAIN% must point to your public IP.
echo.
echo   [2] DNS Verification (Manual TXT Record)
echo       * Works even if port 80 is blocked by your ISP or firewall!
echo       * Certbot will ask you to add a DNS TXT record at your domain provider.
echo.
set /p CHOICE="Enter choice (1 or 2, default is 1): "
if "%CHOICE%"=="" set CHOICE=1

echo.
if "%CHOICE%"=="2" (
    echo [*] Launching Certbot with DNS challenge...
    echo [*] Please follow the on-screen instructions to create the DNS TXT record.
    echo.
    docker compose run --rm certbot certonly --manual --preferred-challenges dns -d %DOMAIN% --email %EMAIL% --agree-tos --no-eff-email
) else (
    echo [*] Ensuring Nginx proxy is running...
    docker compose up -d proxy
    echo.
    echo [*] Requesting certificate from Let's Encrypt via HTTP-01 challenge...
    docker compose run --rm certbot certonly --webroot --webroot-path=/var/www/certbot -d %DOMAIN% --email %EMAIL% --agree-tos --no-eff-email
)

set CERT_SRC=%~dp0..\certbot\conf\live\%DOMAIN%\fullchain.pem
set KEY_SRC=%~dp0..\certbot\conf\live\%DOMAIN%\privkey.pem
set CERT_DEST=%~dp0..\certs\ekalavya.crt
set KEY_DEST=%~dp0..\certs\ekalavya.key

if exist "%CERT_SRC%" (
    echo.
    echo [+] Certificate generated successfully!
    echo [*] Copying certificate into Nginx certs directory...
    copy /y "%CERT_SRC%" "%CERT_DEST%" >nul
    copy /y "%KEY_SRC%" "%KEY_DEST%" >nul
    echo [*] Reloading Nginx Proxy with new trusted certificate...
    docker compose exec proxy nginx -s reload
    echo.
    echo ============================================================================
    echo [SUCCESS] Trusted SSL certificate is now ACTIVE for https://%DOMAIN%/
    echo ============================================================================
) else (
    echo.
    echo [!] Certificate file was not created. Please review the error message above.
    echo     Make sure your domain DNS points to your server's public IP.
)

echo.
pause
