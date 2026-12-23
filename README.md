# Midnight Travel Accounting

The Accounting web application runs on Symfony 6.4, PHP 8.1+, Composer and PDO SQLite. Staff can sign in, view assigned branches and bank/safe accounts, and record same-currency transfers as a cashier. Each posting records the staff member and creates balanced journal lines. A duplicate request returns the original transfer.

## Existing cPanel staging installation

Keep the existing installation at `~/apps/accounting`. Prepare the compatibility release in a separate directory, using the PHP binary already verified on the Accounts host:

```sh
export PATH="/opt/alt/php81/usr/bin:$PATH"
git clone --branch compat/php81 --single-branch https://github.com/rawahnugud/Accounting.git "$HOME/apps/accounting-php81" &&
sh "$HOME/apps/accounting-php81/scripts/prepare-cpanel.sh"
```

If preparation was interrupted after cloning, rerun the script from the same release. It verifies Composer's requirements, links the existing private environment file and database, checks the migration ledger, and renders the login screen locally. The original directory remains necessary for the linked files. Existing staff sign in again after the switch.

After READY, change the Accounts document root to `apps/accounting-php81/public`. With the verified older CageFS deployment, switch off isolation for **accounts.midnighttravel.net only** to inherit PHP 8.1 and access the private application directory. This also makes account-level permissions the boundary between this site and sibling domains. Keep all private files outside the web root. Check HTTPS `/login` for “Staff sign in” and test a staging staff login. To roll back the web change, restore the original document root and per-domain settings. Both releases use the same SQLite database.

## Fresh local installation

Install the locked dependencies with `composer install`. Copy `.env.example` to `.env` and set a private random APP_KEY, or reuse an existing Accounting key. Generate a fresh value with `php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;'`. Set DB_DATABASE to the absolute path to the Accounting SQLite file, and create that empty file. Run `php artisan migrate`. For local development only, start `php -S 127.0.0.1:8000 -t public public/index.php`.

Once a company and branch are provisioned, run `php artisan staff:assign staff@example.test 1 cashier` with the actual email and branch ID. New staff are prompted for a name and password. The viewer role grants read access. Use the administrator control panel and branch posting screen for further setup.

## Verification and scope

`php tests/treasury.php` checks posting, amount precision, tenancy and retries. `python3 tests/staff_http.py` exercises authentication, branch authorization, transfers, CSRF and revocation against temporary data. The three migration names and existing SQLite records are compatible with the Laravel build. The office upgrade below adds accounting workflows using a fourth, additive migration.

## Accounting office upgrade on cPanel

In the active PHP 8.1 release run the following. The upgrade creates a consistent, integrity-checked SQLite snapshot outside the web root before applying pending migrations. Supply the email of the existing owner login explicitly. The script prompts for the chosen password with terminal echo disabled and invalidates old login sessions when they next refresh.

```bash
cd "$HOME/apps/accounting-php81" &&
export PATH="/opt/alt/php81/usr/bin:$PATH" &&
bash scripts/update.sh &&
bash scripts/promote-admin.sh rawah@midnighttravel.net
```

`scripts/update.sh` pulls and runs `scripts/upgrade-office.sh`. It keeps the PHP handler block that cPanel adds to `public/.htaccess`, so the pull no longer conflicts on that file, and it stops if the file has any other local change. The upgrade clears the compiled Symfony cache. The promotion step is only needed once.

For a daily verified snapshot, add a cPanel cron job such as `0 2 * * * export PATH="/opt/alt/php81/usr/bin:$PATH"; bash "$HOME/apps/accounting-php81/scripts/backup.sh"`, using the same PHP path as above. Snapshots go to `~/accounting-backups` (or ACCOUNTING_BACKUPS), daily ones older than 30 days (ACCOUNTING_BACKUP_DAYS) are removed, and a warning is printed if any document does not balance. Copy snapshots off the server from time to time, or let the backup do it:

**Off-site copy.** Create a private file `~/.accounting-offsite` (run `chmod 600 ~/.accounting-offsite`) with the upload address, its login and a long passphrase:

```sh
ACCOUNTING_OFFSITE_URL="https://app.koofr.net/dav/Koofr/accounting-backups/"
ACCOUNTING_OFFSITE_USER="you@example.com:app-password"
ACCOUNTING_BACKUP_PASSPHRASE="a long random phrase kept outside this server"
```

Each backup is then compressed, encrypted with AES-256 and uploaded with curl. Any WebDAV address (Koofr, pCloud, Nextcloud, a NAS) works, and so do `ftps://` or `sftp://` addresses if the host's curl supports them; create the destination folder first. If the upload fails the script exits with an error, so the cron email reports it, and the local snapshot is kept. Old copies are not removed from the destination, so set its own retention or delete old files there. Keep the passphrase somewhere safe off the server, because without it the copies cannot be opened. To restore one, download it and run `openssl enc -d -aes-256-cbc -pbkdf2 -in FILE.sqlite.gz.enc | gunzip > restored.sqlite`, then follow the restore test below.

To promote an existing staff login with its current password, run `php artisan staff:promote EMAIL --keep-password` from the private hosting terminal.

Admin can open the control panel to configure companies, branches, currency precision, dated rates, financial accounts, credit limits, staff logins, branch assignments, employee salary terms and leave. Create a bank or safe before posting cash movements. Set foreign rates as **source currency units per one reporting currency unit**. Company reporting currency is shared by its branches. Record verified opening balances and their dates through the posting form.

Open a branch to enter transactions, preview the signed journal movements and confirm. Use a related document number for partial settlement at historic carrying value. Unlinked receipts and payments are account-level credits. Reissues take incremental selling price and supplier cost. A sale can record the airline commission (an amount or a percentage of the supplier cost), which lowers the supplier balance and is reported as airline commission income. For outside suppliers that add their own service fee, save the fee under **Supplier service fee** in the control panel; the sale form then takes the system price, adds the supplier's fee for the supplier cost and adds our service fee for the selling price. Only staff see these parts; invoices, statements and printouts show the totals. Refunds create independent credit documents; settle them with customer/supplier refund payments. Deleting an entry posts a reversing entry. Reversing a linked chain starts with the most recent dependent document. Debits are positive and credits negative in ledgers. Sales and supplier costs are posted separately. Posting retains the rates used. Payroll takes gross salary plus allowances less deductions. Recovering an advance debits accrued salary and credits staff advances.

The dashboard and group overview show cumulative posted amounts. Management reports use the chosen date range for profit and cash movements and an end date for balances. Filter the ledger by account for a printable statement, or open a document for a receipt. Print to PDF, export CSV, or open the XML workbook in Excel. Accounts with foreign currency exposure are reported at carrying value. Group totals are split by reporting currency.

Users with the viewer role can read their assigned branch. Cashiers can record routine branch transactions. Administrator-only operations, such as opening balances, payroll and creditor obligations, show “Administrator access required” to cashiers and are recorded in the audit log. Admin can manage access, approve requests, reverse documents, close periods, and access all branches. Only the private terminal command grants global admin. Financial documents and journal lines are append-only in the app. The control panel shows the latest audit events.

To test restore, restore the private snapshot to a **new private file**, point a separate installation's DB_DATABASE at it, and run integrity and ledger checks. For rollback, record the pre-update commit before pulling. Roll the code back to that revision and retain the upgraded database for investigation. The new tables are additive. Restoring an older database discards later entries and requires a maintenance window and explicit approval. Keep private copies of the environment file, application key and database backups together under controlled access.

Run `php tests/books.php`, `php tests/migration.php`, `php tests/treasury.php`, and `python3 tests/staff_http.py` using the target PHP CLI. Acceptance data is synthetic. Confirm local payroll rules, reporting periods, balances and the preferred refund workflow with the accountant before entering live financial records.

Matching open items and bank, supplier and statement reconciliation are retired. Deleting a document that still has an old allocation removes the allocation and reverses its FX document. Each branch can set a unique printable document prefix and sequence. The internal D-number remains a stable link for allocations and reversals.

Fees and creditor obligations take an optional expense category, and the profit and loss splits other expenses by category. Record a creditor loan as **Receive a loan from a creditor**: it debits the bank or safe instead of an expense, and repayments can link to it. Management reports add balance sheet totals with a balance check and an aging table of open customer and supplier items by days past due. The dashboard cards show this month's sales and gross profit. The general ledger screen shows the latest 500 lines, while CSV and Excel exports include every line. Dates follow Sudan time (Africa/Khartoum). The books are dual currency: sales, supplier costs, fees and owner equity are posted in the currency of the operation, each account keeps its own currency, and every line also stores its USD value. The dashboard and management reports show USD and SDG side by side with a USD total, and general accounts have a statement per currency. Staff may enter the agreed exchange rate on any cross-currency operation; the document records who set it. Staff roles are Administrator (everything, including the control panel), Sales (every operation, edits, deletions, matching and reports, but no control panel) and Viewer (read only); administrators assign them under Manage branch access. Sales staff and administrators can edit or delete any entry from the ledger, recent sales, customer and supplier statements or the document page; both keep the original and post a reversal behind the scenes. The screens say Delete rather than Void, because void means cancelling a ticket in travel. A deleted entry and its reversal drop out of a statement when both fall in its period. To re-rate past entries, use Re-rate past entries in the control panel with a currency, date range, new rate and optional customer or supplier; invoices with linked payments are skipped and listed. The sign-in page has Forgot password, which emails a one-hour link through the host's PHP mail(); administrators can also use Set staff password. New staff logins no longer ask for a currency. When a branch has no rate on or before a date, posting uses the latest company rate on or before that date, then the first later rate. Operation forms no longer ask for a due date or notes: each item is due on its document date, so the aging table counts days since the document. Installment schedules keep their own dates. Deleting a document in a closed period posts the reversal on today's date. Staff can discard an unfinished entry from the dashboard. Addresses are short: /dashboard, /sale (or any operation, such as /receipt or /supplier-payment), /d/5 for a document, /edit/5, /ledger, /statement, /reports and /settings; a branch other than the user's main one adds ?branch=N, and old /branches/N/office/... and /control links redirect. Operation forms hide the exchange rate until the chosen accounts use different currencies, pick the only bank or safe (or the one last used on that device), and fill the customer and amount when an open invoice is chosen; the document page offers to record another of the same operation. The statements page lists customer, supplier, bank and safe balances when no account is chosen; picking an account opens its statement, document numbers open the document, a search box filters the lines, and customer and supplier statements offer Record receipt or Pay supplier with the account filled in. Scheduled installments leave the dashboard once repayments cover them, and the aging table applies unmatched payments and credits to the oldest amounts first.

The control panel supports customer and supplier credit limits, scheduled creditor installments, salary terms and leave decisions. Group overview aggregates only like reporting currencies. Scheduled rates are manual. Ticket entry is manual. Live GDS importing and dedicated BSP settlement are outside the agreed v5 brief. Run `python3 tests/upgrade.py` for a synthetic legacy upgrade, verified backup restore, promotion, and concurrent retry check.

### Current and non-current accounts

The chart of accounts and balance sheet now use current assets, non-current assets, current liabilities, non-current liabilities, expenses, revenue and equity. Ordinary operating-cycle balances are current by default, and debit/credit balances determine whether a customer or supplier belongs on the asset or liability side. Unreviewed creditor balances stay current and are flagged for review; a missing maturity date is not evidence of a long-term liability.

An administrator may open **Review account maturity** from a statement, chart or balance-sheet review warning, choose the reporting date, and enter the non-current portion in that account's own currency (zero confirms current classification). For assets use the normal operating cycle and expected realization/restrictions; for liabilities consider operating-cycle settlement, the 12-month rule, and the right to defer at the report date. The saved review is date-specific, append-only and audited. If the account's booked balance or ledger line count changes on or before that date, the review is invalidated and must be redone. Reports preserve booked totals; a split balance appears under both relevant headings, while an individual statement still shows every movement for the account.

An administrator can quick-add a fixed asset account from **Non-current assets**, record an opening value not already in the books, post a cash/bank-funded purchase, and record depreciation manually. The asset's historic cost is in the branch reporting currency and accumulated depreciation is tracked separately; depreciation expense is included in profit and loss. Review depreciation amounts and timing with the accountant; no automatic depreciation schedule, asset disposal workflow, or conversion of existing expense entries is performed. Never enter an old purchase twice. All new asset operations use the normal append-only ledger, period restrictions and reversal checks. A salary accrual debits salary and wage expense and credits salary and wage payable; a payment debits the liability and credits cash, not expense again.

Run `php tests/classification.php` and `python3 tests/classification_http.py` in addition to the existing acceptance checks. The migration is additive and does not create any balances or change previous journal entries.

## One-time trial-to-live cutover

**Only use when every recorded transaction is trial data.** Stop all staff posting, close open forms, cancel any staged CSV import, and ensure no automated writer is operating. This is not a normal accounting correction, and the normal update does not run this command.

On the active cPanel release, preview the count of transactions and dependent records without changing the database:

```bash
cd "$HOME/apps/accounting-php81" &&
export PATH="/opt/alt/php81/usr/bin:$PATH" &&
php scripts/reset-trial.php
```

After reviewing the dry run and confirming that every recorded financial transaction is disposable, execute the explicit cutover as the server owner. Use the email of an existing administrator:

```bash
php scripts/reset-trial.php --apply --confirm=RESET-TRIAL-ENTRIES --actor=ADMIN_EMAIL
```

The script locks all database writes, creates and verifies a private full SQLite snapshot (in ACCOUNTING_BACKUPS or ~/accounting-backups), clears recorded transactions, opening balances, pending requests, settlements, legacy profit distributions, reconciliations, import histories, period closures and balance classifications. Original triggers are restored inside the transaction; any failure rolls back. Trial financial audit events are archived in the full backup, while administrative and security audit history is retained and a reset event is recorded. It does not change users, accounts, currencies, rates, credit/salary terms, staff leave, company settings, or existing numbering counters. It refuses unknown/missing tables and active import previews. Retain the snapshot privately and copy it off-site before live trading. A complete restore replaces the entire database; do not restore over subsequently recorded live transactions. After a successful reset, sign in afresh and record verified actual opening balances for every relevant account and currency before posting live business.

## Hidden owner maintenance and staff view

The financial reset remains CLI-only by default. To enable the hidden web option, set `ACCOUNTING_RESET_OWNER_EMAIL` to the exact email of an existing administrator in the private deployed `.env` (never commit that file). In Settings, open Administration; only that configured administrator sees Reset financial data. Other staff and admins receive a 404 at its direct URL. Other administrators cannot change that configured owner's password or access through Settings. Leave the value empty to remove the web option while retaining the CLI. The page requires HTTPS, a current password, a five-minute one-use preview and exact confirmation phrase, and stops if any disposable financial records changed since preview. Stop all staff posting first. Backup and rollback logic is shared with the CLI; no reset runs automatically.

Administrators can open Settings > Administration > View as staff, select a non-admin account, and re-enter their current password. The session is time-limited, identifies the actual staff identity, and **blocks production write requests** (except read-only search and exiting). The actual administrator is logged on start and explicit exit. Exit staff view signs out; re-authenticate as your administrator account. On the isolated sandbox, ordinary staff operations are allowed and accompanied by an additional audit event naming the actual administrator. No impersonation of other administrators is allowed.

## Isolated sandbox on the existing cPanel hosting account

Create a separate HTTPS subdomain such as accounts-test.midnighttravel.net with document root `apps/accounting-sandbox/public`. Do not point the live hostname at it. Use the existing PHP CLI and a separate checkout:

```bash
export PATH="/opt/alt/php81/usr/bin:$PATH"
git clone --branch compat/php81 --single-branch https://github.com/rawahnugud/Accounting.git "$HOME/apps/accounting-sandbox"
cd "$HOME/apps/accounting-sandbox"
bash scripts/prepare-sandbox.sh accounts-test.midnighttravel.net
```

The setup refuses any existing environment or database, installs the same locked packages, creates a fresh private SQLite database, separate session storage and application key, synthetic training accounts, and two randomly generated administrator/staff credentials that appear only in the terminal. Save them securely. Never copy the live .env, live database or live credentials into the sandbox. The sandbox uses a test-only banner and separate session cookie, refuses a mismatched database/storage path, and does not send recovery emails or upload backups to production destinations. It has no live financial data. Keep the sandbox running on the same hosting plan only if sufficient storage and subdomains are available. Production and sandbox updates are separate checkouts; update each with its own `scripts/update.sh`. Only the sandbox administrator sees its own reset option; clearing test data cannot modify the live database.


## Importing legacy account statements

In **Control panel > Import and export**, upload the old system's text-based PDF statement or CSV (including Arabic Windows-1256 exports). Select customer, supplier or creditor, then history or closing balance only. **Check files** validates the statement first; confirm **Import** only after reviewing the result. PDF uses the locked, free Smalot PDFParser package locally on PHP 8.1, including installations with the mbstring polyfill. No external PDF executable or remote service is required. Poppler remains an optional fallback when installed. CSV remains available. Password-protected, scanned, unsupported layouts and PDFs over 100 pages are rejected; PDF support expects the legacy Arabic report with a text layer and separate debit/credit columns, a closing balance and totals. Continuation pages without repeated headings are supported. A receipt may contain multiple movements within one statement; exact repeat imports are recognized. Do not import both formats of the same statement. Historical rates in PDFs are captured in the notes, not multiplied into the statement currency. No database schema change is required.
