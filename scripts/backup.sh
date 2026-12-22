#!/usr/bin/env bash
# Verified SQLite snapshot outside the web root. Run daily from cPanel Cron Jobs (see README).
# An optional first argument names the snapshot, for example "pre-office" before an upgrade.
set -euo pipefail
cd "$(dirname "$0")/.."
umask 077
prefix=${1:-daily}
backup_dir=${ACCOUNTING_BACKUPS:-"$HOME/accounting-backups"}
mkdir -p "$backup_dir"
export ACCOUNTING_BACKUPS="$backup_dir"
trap 'touch "$backup_dir/.failed"; echo "Accounting backup failed. Check storage and off-site delivery." >&2' ERR
backup=$(php -r '
require "bootstrap/runtime.php";
echo App\Security\Snapshots::create(App\Database::open(), $argv[1]);
' "$prefix")
echo "Verified database backup: $backup"
# Daily snapshots older than ACCOUNTING_BACKUP_DAYS (default 30) are removed; named snapshots are kept.
find "$backup_dir" -maxdepth 1 -name 'daily-*.sqlite' -mtime +"${ACCOUNTING_BACKUP_DAYS:-30}" -delete
# Off-site copy: when ACCOUNTING_OFFSITE_URL is set (normally in the private file ~/.accounting-offsite, see README),
# the snapshot is compressed, encrypted with ACCOUNTING_BACKUP_PASSPHRASE and uploaded with curl, so the books
# survive the loss of this server. A failed upload exits non-zero, so cron reports it; the local snapshot stays.
offsite_file=${ACCOUNTING_OFFSITE_FILE:-"$HOME/.accounting-offsite"}
if [ -f "$offsite_file" ]; then . "$offsite_file"; fi
if [ "$prefix" != halfhour ] && [ -n "${ACCOUNTING_OFFSITE_URL:-}" ]; then
    : "${ACCOUNTING_BACKUP_PASSPHRASE:?Set ACCOUNTING_BACKUP_PASSPHRASE to encrypt the off-site copy.}"
    sealed="$backup.gz.enc"
    trap 'rm -f "$sealed"' EXIT
    gzip -c "$backup" | ACCOUNTING_BACKUP_PASSPHRASE="$ACCOUNTING_BACKUP_PASSPHRASE" \
        openssl enc -aes-256-cbc -pbkdf2 -salt -pass env:ACCOUNTING_BACKUP_PASSPHRASE -out "$sealed"
    login=(); if [ -n "${ACCOUNTING_OFFSITE_USER:-}" ]; then login=(--user "$ACCOUNTING_OFFSITE_USER"); fi
    curl --connect-timeout 20 --max-time 300 --fail --silent --show-error --retry 3 --ftp-create-dirs ${login[@]+"${login[@]}"} -T "$sealed" "${ACCOUNTING_OFFSITE_URL%/}/$(basename "$sealed")"
    touch "$backup_dir/.uploaded"
    echo "Off-site copy uploaded: $(basename "$sealed")"
fi
