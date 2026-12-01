#!/usr/bin/env bash
# ============================================================================
# DRONACHARYA / EKALAVYA LMS - AUTOMATED CERTBOT SSL CERTIFICATE SETUP
# Domain: lms.dronacharya.com
# ============================================================================
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(dirname "$SCRIPT_DIR")"
DOMAIN="lms.dronacharya.com"
EMAIL="admin@dronacharya.com"

echo ""
echo "============================================================================"
echo "  DRONACHARYA LMS - LET'S ENCRYPT SSL CERTIFICATE SETUP"
echo "============================================================================"
echo "  Domain Name : ${DOMAIN}"
echo "  Contact     : ${EMAIL}"
echo "============================================================================"
echo ""

mkdir -p "${ROOT_DIR}/certbot/conf" "${ROOT_DIR}/certbot/www"

echo "Choose verification method for ${DOMAIN}:"
echo "  [1] Standard HTTP Verification (port 80 must be forwarded)"
echo "  [2] DNS Verification (manual TXT record - works behind firewall)"
read -rp "Enter choice (1 or 2, default is 1): " CHOICE
CHOICE="${CHOICE:-1}"

if [ "$CHOICE" = "2" ]; then
    echo "[*] Requesting certificate via DNS-01 challenge..."
    docker compose run --rm certbot certonly --manual --preferred-challenges dns \
        -d "${DOMAIN}" --email "${EMAIL}" --agree-tos --no-eff-email
else
    echo "[*] Ensuring Nginx proxy is running..."
    docker compose up -d proxy
    echo "[*] Requesting certificate via HTTP-01 challenge..."
    docker compose run --rm certbot certonly --webroot \
        --webroot-path=/var/www/certbot \
        -d "${DOMAIN}" --email "${EMAIL}" --agree-tos --no-eff-email
fi

CERT_SRC="${ROOT_DIR}/certbot/conf/live/${DOMAIN}/fullchain.pem"
KEY_SRC="${ROOT_DIR}/certbot/conf/live/${DOMAIN}/privkey.pem"
CERT_DEST="${ROOT_DIR}/certs/ekalavya.crt"
KEY_DEST="${ROOT_DIR}/certs/ekalavya.key"

if [ -f "$CERT_SRC" ]; then
    echo "[+] Certificate acquired successfully!"
    cp -f "$CERT_SRC" "$CERT_DEST"
    cp -f "$KEY_SRC" "$KEY_DEST"
    chmod 644 "$CERT_DEST"
    chmod 600 "$KEY_DEST"
    echo "[*] Reloading Nginx..."
    docker compose exec proxy nginx -s reload
    echo "============================================================================"
    echo "[SUCCESS] SSL certificate installed and active for https://${DOMAIN}/"
    echo "============================================================================"
else
    echo "[!] Certificate generation was not completed."
fi
