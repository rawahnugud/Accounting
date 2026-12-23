#!/usr/bin/env bash
# Verified SQLite snapshot outside the web root. Run daily from cPanel Cron Jobs (see README).
# An optional first argument names the snapshot, for example "pre-office" before an upgrade.
set -euo pipefail
cd "$(dirname "$0")/.."
umask 077
prefix=${1:-daily}
if [[ $(basename "$(pwd -P)") == accounting-sandbox ]]; then
    backup_dir="$(pwd -P)/sandbox-backups"
else
    backup_dir=${ACCOUNTING_BACKUPS:-"$HOME/accounting-backups"}
fi
mkdir -p "$backup_dir"
backup_dir=$(cd "$backup_dir" && pwd -P)
public_dir=$(cd public && pwd -P)
case "$backup_dir/" in "$public_dir/"*) echo 'Backups must stay outside public/.' >&2; exit 1;; esac
backup=$(mktemp "$backup_dir/$prefix-$(date -u +%Y%m%d-%H%M%S)-XXXXXXXX.sqlite")
php -r '
require "bootstrap/runtime.php";
$db = App\Database::open();
$db->exec("VACUUM INTO ".$db->quote($argv[1]));
$backup = new PDO("sqlite:".$argv[1]);
if ($backup->query("PRAGMA integrity_check")->fetchColumn() !== "ok") {
    throw new RuntimeException("Backup integrity check failed.");
}
echo "Verified database backup: ".$argv[1].PHP_EOL;
// Every document must balance in the reporting currency. Posting checks this; the snapshot proves nothing slipped past.
$bad = $backup->query("SELECT 1 FROM sqlite_master WHERE name=\x27entries\x27")->fetchColumn()
    ? $backup->query("SELECT document_id FROM entries GROUP BY document_id HAVING SUM(base_minor)<>0 LIMIT 5")->fetchAll(PDO::FETCH_COLUMN) : [];
if ($bad) { fwrite(STDERR, "WARNING: unbalanced documents D-".implode(", D-", $bad).". Tell the developer.".PHP_EOL); }
' "$backup"
# Daily snapshots older than ACCOUNTING_BACKUP_DAYS (default 30) are removed; named snapshots are kept.
find "$backup_dir" -maxdepth 1 -name 'daily-*.sqlite' -mtime +"${ACCOUNTING_BACKUP_DAYS:-30}" -delete
# Off-site copy: when ACCOUNTING_OFFSITE_URL is set (normally in the private file ~/.accounting-offsite, see README),
# the snapshot is compressed, encrypted with ACCOUNTING_BACKUP_PASSPHRASE and uploaded with curl, so the books
# survive the loss of this server. A failed upload exits non-zero, so cron reports it; the local snapshot stays.
# Never send synthetic training records to the production off-site destination.
if [[ $(basename "$(pwd -P)") == accounting-sandbox ]]; then exit 0; fi
offsite_file=${ACCOUNTING_OFFSITE_FILE:-"$HOME/.accounting-offsite"}
if [ -f "$offsite_file" ]; then . "$offsite_file"; fi
if [ -n "${ACCOUNTING_OFFSITE_URL:-}" ]; then
    : "${ACCOUNTING_BACKUP_PASSPHRASE:?Set ACCOUNTING_BACKUP_PASSPHRASE to encrypt the off-site copy.}"
    sealed="$backup.gz.enc"
    trap 'rm -f "$sealed"' EXIT
    gzip -c "$backup" | ACCOUNTING_BACKUP_PASSPHRASE="$ACCOUNTING_BACKUP_PASSPHRASE" \
        openssl enc -aes-256-cbc -pbkdf2 -salt -pass env:ACCOUNTING_BACKUP_PASSPHRASE -out "$sealed"
    login=(); if [ -n "${ACCOUNTING_OFFSITE_USER:-}" ]; then login=(--user "$ACCOUNTING_OFFSITE_USER"); fi
    curl --fail --silent --show-error --retry 3 --ftp-create-dirs ${login[@]+"${login[@]}"} -T "$sealed" "${ACCOUNTING_OFFSITE_URL%/}/$(basename "$sealed")"
    echo "Off-site copy uploaded: $(basename "$sealed")"
fi
