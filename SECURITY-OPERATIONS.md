# Midnight Accounting · Security and recovery

## Activate on the host

1. Confirm the app directory is private and only public/ is served. Check free space for roughly 105 database copies plus manual and pre-update copies, temporary files and growth. Keep a separate verified backup before deployment. Retain the current commit ID, PHP configuration and application key privately. Never commit a database, key or recovery file.
2. Verify the web and CLI runtimes have current security fixes and enable sodium on both. Use a supported PHP version after staging checks. Run the normal scripts/update.sh after merge. This applies migration 016 and signs staff out on their next protected request. Existing staff roles remain unchanged.
3. Replace any shared password through staff settings. Use separate named accounts. Each administrator opens Control panel → Security & backups → Set up authenticator. Store the time-based setup key in a secure offline recovery vault before confirming it with the current password and code. Setup expires after ten minutes. Sign in with the next code. Never send setup keys or passwords in chat. Enrollment is per administrator. A password reset does not remove the second factor.
4. The default directory is ~/accounting-backups for the ~/apps/accounting-php81 installation. Use mode 700. If using ACCOUNTING_BACKUPS, configure the same private absolute directory in the web environment and cron. Keep it outside every web root. Ensure the site isolation rules allow this private path for Accounting only. If the panel reports unavailable, keep backups private and verify the host permissions.
5. Configure the existing ~/.accounting-offsite file as described in README.md with a private HTTPS destination and a separate long passphrase. Store the passphrase, APP_KEY, release ID and configuration separately from the host. Use an account with restricted write permissions and storage with independent version history. The off-site file contains SQLite data only. Retain uploaded files separately from server retention.
6. Test once in Terminal with the deployment PHP path. Check that bash, flock, GNU date, hard links, gzip, openssl and curl are available.

```bash
cd "$HOME/apps/accounting-php81" &&
export PATH="/opt/alt/php81/usr/bin:$PATH" &&
bash scripts/scheduled-backup.sh
```

In cPanel Cron Jobs replace any previous daily job with one job at minutes 0 and 30 of every hour. Set Cron Email to a monitored mailbox. Do not suppress errors.

```bash
export PATH="/opt/alt/php81/usr/bin:$PATH"; bash "$HOME/apps/accounting-php81/scripts/scheduled-backup.sh"
```

Success is silent. Check the panel after the next tick. Local copies are retained for approximately 48 hours, daily for 30 days, weekly for 92 days and monthly for 366 days. Manual and pre-update snapshots require separate retention review. A failed job sends output to cron and retries the daily work at the next tick. A stopped scheduler cannot email. Check timestamps independently. The panel flags local checks older than 45 minutes and daily checks older than 26 hours. The upload time confirms curl success only. Verify receipt in remote storage and test a download. Keep a disconnected copy.

## Recovery drill and real incidents

The panel checks a temporary copy for SQLite integrity, foreign keys and balanced documents. It never overwrites production. Check a downloaded encrypted daily copy monthly on an isolated system. Use the matching release and private keys. Set ACCOUNTING_BACKUPS to a new private directory on this separate installation. Never load a file from an untrusted source.

```bash
set -eo pipefail
umask 077
export ACCOUNTING_BACKUPS="$(mktemp -d)"
read -rsp "Backup passphrase " RECOVERY_PASS
echo
export RECOVERY_PASS
openssl enc -d -aes-256-cbc -pbkdf2 -pass env:RECOVERY_PASS -in "$HOME/downloaded.sqlite.gz.enc" | gzip -dc > "$ACCOUNTING_BACKUPS/check.sqlite"
unset RECOVERY_PASS
php scripts/prepare-recovery.php check.sqlite --prepare-copy
```

The command stages an isolated copy for the current schema and clears sessions and password reset tokens. For a local drill choose a snapshot filename from the panel instead. For legacy backups migrate a separate copy first. Point only the isolated installation at the staged database. Check sign-in, last posted document, cash, bank, customer and supplier balances in each currency. Compare to independent records. Confirm the authenticator and account list are current. Record elapsed time, snapshot timestamp and any transactions to re-enter.

For a real recovery, require owner authentication and explicit approval of the snapshot and data-loss window. Stop new entries and cron, preserve the current database and logs, and repeat the isolated checks. Reconcile later entries, review roles and remove stale access before redirecting the application to the verified recovery database. Never copy over an open SQLite file. Restart with a fresh session directory and verify the first backup before reopening. Keep the original database offline. A code rollback alone cannot undo data changes.
