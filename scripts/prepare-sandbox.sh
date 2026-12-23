#!/usr/bin/env bash
# Run in a NEW checkout named accounting-sandbox, never in the live release.
set -euo pipefail
cd "$(dirname "$0")/.."
root=$(pwd -P)
host=${1:-accounts-test.midnighttravel.net}
if [[ $(basename "$root") != accounting-sandbox || ! "$host" =~ ^[a-z0-9][a-z0-9.-]+[a-z0-9]$ || "$host" == accounts.midnighttravel.net ]]; then
    echo 'Use a separate accounting-sandbox checkout and a separate HTTPS hostname.' >&2; exit 1
fi
if [[ -e .env || -L .env || -e database/sandbox.sqlite || -L database/sandbox.sqlite || -L database || -L storage ]]; then
    echo 'Existing sandbox files or links detected. Refusing to overwrite or reuse a database.' >&2; exit 1
fi
umask 077
mkdir -p storage/framework/{sessions,cache/data,views} storage/logs storage/app/private/imports sandbox-backups
key=$(php -r 'echo "base64:".base64_encode(random_bytes(32));')
(
    set -o noclobber
    : > database/sandbox.sqlite
    cat > .env <<EOF
APP_ENV=prod
APP_DEBUG=false
APP_KEY=$key
APP_URL=https://$host
DB_CONNECTION=sqlite
DB_DATABASE="$root/database/sandbox.sqlite"
LARAVEL_STORAGE_PATH="$root/storage"
ACCOUNTING_SANDBOX=1
ACCOUNTING_BACKUPS="$root/sandbox-backups"
ACCOUNTING_RESET_OWNER_EMAIL=sandbox-admin@example.test
EOF
)
chmod 600 .env database/sandbox.sqlite
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
php artisan migrate --force
php scripts/seed-sandbox.php
echo "Sandbox prepared. In cPanel point $host at $root/public and enable HTTPS. Do not point your live domain here."
