# Koofr database backups

Use the production cPanel account. Create a dedicated Koofr app password, then run `bash scripts/koofr.sh setup` in the app directory with the deployed PHP CLI on PATH. This immediately sends an encrypted database backup to the Midnight-Accounting folder and verifies the downloaded copy. The private credentials file in ~/.accounting-koofr stores the app login and recovery passphrase for unattended use. Protect the hosting account and keep the recovery passphrase separately in a password manager. Do not share either secret.

After a successful test, schedule the following in cPanel Cron Jobs at minute 0 every hour. The script selects 02:00 Africa/Khartoum internally. Use one job only. If replacing a local-only daily backup job, check the new job before removing the old one. Set Cron Email and check the daily verification message. If a message is missing, check the job and Koofr directly.

```sh
export PATH="/opt/alt/php81/usr/bin:$PATH" && bash "$HOME/apps/accounting-php81/scripts/koofr.sh" hourly
```

Use `bash scripts/koofr.sh run` for an extra verified upload. Daily local files use the existing 30-day default. No remote files are deleted. Monitor both quotas, keep separate offline backups and maintain a hosting backup for files outside SQLite. This job does not back up other systems.

## Test recovery

On a private machine download a .sqlite.gz.enc file. In a new empty directory, use Bash with OpenSSL, gzip and SQLite installed. The prompt asks for the recovery passphrase. Never target the live database.

```bash
set -o pipefail
umask 077
openssl enc -d -aes-256-cbc -pbkdf2 -in FILE.sqlite.gz.enc | gzip -dc > recovered.sqlite && sqlite3 recovered.sqlite 'PRAGMA integrity_check;'
```

Require a successful command and an `ok` result. Verify the latest postings, trial balance and account totals in an isolated test installation before relying on the backup.
