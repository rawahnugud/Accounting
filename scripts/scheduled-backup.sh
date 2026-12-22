#!/usr/bin/env bash
# cPanel cron every 30 minutes. Silent on success so cron can email failures.
set -euo pipefail
cd "$(dirname "$0")/.."
umask 077
dir=${ACCOUNTING_BACKUPS:-"$HOME/accounting-backups"}
mkdir -p "$dir"
trap 'touch "$dir/.failed"; echo "Accounting scheduled backup failed" >&2' ERR
exec 9>"$dir/.lock"
flock -n 9
bash scripts/backup.sh halfhour >/dev/null
touch "$dir/.scheduled"
# Retry the daily job on the next tick if either upload or recovery verification failed.
if [[ ! -f "$dir/.daily" || $(date -u -r "$dir/.daily" +%F) != $(date -u +%F) ]]; then
    bash scripts/backup.sh daily >/dev/null
    export ACCOUNTING_BACKUPS="$dir"
    daily=$(php -r 'require "bootstrap/runtime.php"; echo App\Security\Snapshots::drill("daily-");')
    for period in weekly monthly; do
        format=%G-%V
        if [[ $period == monthly ]]; then format=%Y-%m; fi
        name="$dir/$period-$(date -u +"$format").sqlite"
        if [[ ! -e "$name" ]]; then ln "$daily" "$name"; fi
    done
    touch "$dir/.daily"
fi
find "$dir" -maxdepth 1 -type f \( -name 'halfhour-*.sqlite' -mmin +2880 -o -name 'weekly-*.sqlite' -mtime +92 -o -name 'monthly-*.sqlite' -mtime +366 \) -delete
rm -f "$dir/.failed"
