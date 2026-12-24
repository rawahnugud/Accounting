# Historical imported exchange-rate correction

The original statement reports native account amounts. Its printed rate may be quoted against the legacy ledger's base currency instead of the current system's reporting currency. Never treat a legacy quote as a USD-based rate without evidence. The import check now rejects a rate first effective after the transaction date and the known mistaken USD-based SDG/AED quotes (1 SDG, 367 or 3,400 AED per USD).

This server-only maintenance command corrects migrated **opening** documents that are simple, balanced, same-currency account/equity pairs and are still owned by an active import batch. No normal transactions, account records, live exchange-rate settings, original entries or audit records are rewritten. Closed periods, linked activity, unsettled allocations and accounts with other activity are blocked for individual review. Unmapped entries (including manually entered opening balances) are reported, not changed.

1. Stop staff posting. Obtain an administrator-approved historical schedule in the new reporting-currency quotation, with evidence for each date. Use a private CSV outside the web root with header:
   ```csv
   day,currency,old_rate,new_rate,evidence
   ```
   Every rule matches both date and the rate actually stored on the entry. Only AED permits a wildcard day for a separately approved fixed historical rate. A conflicting or missing dated SDG rate must be reviewed, not approximated from today's rate.
2. Run a dry run. The command prints a count, before/after signed reporting amount in minor units, entries requiring review, and a digest. Example:
   ```bash
   php scripts/correct-import-rates.php --branch=1 --actor=ADMIN_EMAIL --rates="$HOME/approved-rates.csv"
   ```
3. Check the count and all exceptions against the original statements. If the scope and rates are approved, repeat with `--apply=PREVIEW_DIGEST`. The command acquires a write lock, recomputes the preview, creates and integrity-checks a private SQLite backup before writing, and records the source, original rate, new rate and replacement IDs in the audit log. Original documents are reversed on their dates and replaced with exactly the same signed native amounts. Active import batches point at the replacements, allowing the normal import-cancellation process to work. If native balances, double-entry balance or foreign keys fail verification, the entire transaction rolls back.
4. Reconcile native balances against the source statements again and verify the reporting balances. Do not consider missing or conflicting dates, unmatched files, or discrepancies in the source statement resolved by this tool. Current exchange-rate settings must be checked separately.

This is a correction of migrated opening movements, not a reconstruction of historic sales, expenses, or profit.
