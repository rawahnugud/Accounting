#!/usr/bin/env bash
# Production only. Run setup interactively, then run "hourly" from cPanel.
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."
die() { echo "$*" >&2; exit 1; }
[[ $(basename "$(pwd -P)") != accounting-sandbox && ${ACCOUNTING_SANDBOX:-0} != 1 ]] || die 'Sandbox uploads disabled.'
mode=${1:-run}
case "$mode" in
  hourly) [[ $(TZ=Africa/Khartoum date +%H) == 02 ]] || exit 0 ;;
  setup|run) ;;
  *) die 'Use setup, run or hourly.' ;;
esac
private="$HOME/.accounting-koofr"
config="$private/credentials"
mkdir -p "$private"
chmod 700 "$private"
work=$(mktemp -d "$private/test.XXXXXXXX")
trap 'rm -rf -- "$work"' EXIT
trap 'echo "Accounting backup failed. Check Koofr and cPanel storage." >&2' ERR
if [[ $mode == setup ]]; then
  [[ ! -e $config ]] || die 'Already configured. Run bash scripts/koofr.sh run to test again.'
  IFS= read -rp 'Koofr email: ' email
  IFS= read -rsp 'Koofr app password (hidden): ' password; echo
  [[ $email == *@* && $email != *:* && -n $password ]] || die 'Email and app password required.'
  echo 'Save a separate recovery passphrase in your password manager, outside this server.'
  IFS= read -rsp 'New recovery passphrase (20+ characters, hidden): ' key; echo
  IFS= read -rsp 'Repeat recovery passphrase: ' repeat; echo
  [[ ${#key} -ge 20 && $key == "$repeat" && $key != "$password" ]] || die 'Check passphrase length and confirmation. Use a separate passphrase.'
  printf '%s\n%s\n' "$email:$password" "$key" > "$work/credentials"
  config="$work/credentials"
fi
[[ -s $config ]] || die 'Run bash scripts/koofr.sh setup first.'
{ IFS= read -r login; IFS= read -r key; } < "$config"
[[ -n $login && -n $key ]] || die 'Incomplete settings.'
# Keep secrets out of command lines, cron mail and the web root.
printf '%s' "$login" | openssl base64 -A > "$work/auth"
printf 'header = "Authorization: Basic %s"\n' "$(cat "$work/auth")" > "$work/curl"
printf '%s\n' "$key" > "$work/pass"
dav() {
  curl -q --config "$work/curl" --proto '=https' --silent --show-error --connect-timeout 20 --max-time 600 --retry 2 --write-out '%{http_code}' "$@"
}
folder=https://app.koofr.net/dav/Koofr/Midnight-Accounting
if [[ $mode == setup ]]; then
  code=$(dav -X MKCOL -o /dev/null "$folder/")
  [[ $code == 201 || $code == 405 ]] || die "Koofr folder setup failed (HTTP $code). Check app password and access."
fi
# Use the same verified daily snapshot and retention policy as the local job.
export ACCOUNTING_OFFSITE_FILE=/dev/null ACCOUNTING_OFFSITE_URL=''
bash scripts/backup.sh daily > "$work/report"
snapshot=$(sed -n 's/^Verified database backup: //p' "$work/report")
[[ -s $snapshot ]] || die 'No verified snapshot found.'
name="$(basename "$snapshot").gz.enc"
gzip -c "$snapshot" | openssl enc -aes-256-cbc -pbkdf2 -salt -pass "file:$work/pass" -out "$work/sealed"
code=$(dav -T "$work/sealed" -o /dev/null "$folder/$name")
[[ $code == 2?? ]] || die "Upload failed (HTTP $code). Local backup retained."
code=$(dav -o "$work/download" "$folder/$name")
[[ $code == 200 ]] || die "Download check failed (HTTP $code)."
cmp -s "$work/sealed" "$work/download" || die 'Remote backup differs from upload.'
openssl enc -d -aes-256-cbc -pbkdf2 -pass "file:$work/pass" -in "$work/download" | gzip -dc | cmp - "$snapshot"
if [[ $mode == setup ]]; then
  ln "$work/credentials" "$private/credentials"
  echo 'Setup verified. Add the hourly cPanel job for 02:00 Sudan time.'
fi
echo "Koofr backup verified: $name"
