# Performance and scalability review

Base: `compat/php81`, after the settled-profit sharing change (PR 133). The repository's default `main` is the older treasury application. This change is deliberately additive: no change to posting amounts, rounding, FX policy, permissions, audit triggers, backup scripts, or paid infrastructure.

| Area | Finding / action |
| --- | --- |
| N+1 queries | Recent dashboard records were already batched. Profit settlement party lookups now use an exact primary-key join, retaining the original account-string and branch predicates. Linked payment FX is fetched in its existing query instead of one PHP query per payment. Remaining per-document settlement evidence reads are intentional pending full PHP profiling. |
| Indexes | Existing account, document, related-payment, match and reversal indexes stay. Migration 018 adds branch/reversal/document ordering, branch/kind/date, and legacy treasury branch/date indexes. |
| Cache static data | Existing request-scoped display rate and translation caches, compiled Twig, and immutable browser asset cache remain. No cross-request cache of live balances, FX, open liabilities, or profit. |
| Lazy-loaded images | UI uses small, shared brand logos, not attachment galleries. Keep logos eager, particularly for PDF/print correctness; no useful lazy-loading target was found. |
| Optimistic UI | Intentionally not applied to financial writes. The existing busy guard and server-confirmed feedback remain. |
| Pagination | General ledger shows up to 100 whole matching documents per page; totals and CSV/Excel exports remain unpaged. Page-only print warning and bilingual navigation are provided. Offset paging reflects live data; newly posted or reversed records can shift page boundaries. Account statements remain complete to preserve running balances and print/export. |
| Financial calculations | Reuse the same grouped balance rows for classification and the balance sheet. Skip redundant open-items reads on non-settlement forms and unused totals/display conversion in exports. Booked integer amounts unchanged. |
| Atomic writes | Existing BEGIN IMMEDIATE, rollback, append-only journal and audit triggers retained. |
| Duplicate submissions | Existing scoped unique request keys, fingerprints, and browser submission guard retained. |
| Search debounce | Existing workspace search uses 180 ms delay, request cancellation and stale-result protection. Retained. Ledger filter remains explicit submit. |
| Asset compression | Existing Apache DEFLATE and versioned static caching retained. No new external assets. |
| Slow queries | Optional `ACCOUNTING_SLOW_QUERY_MS=200` in private environment configuration logs office read time and query hash only, never SQL or parameter data. Disabled by default. Existing `php scripts/time-pages.php` measures real server page timings (admin-only shell). |
| Concurrent writes | Existing SQLite busy timeout, BEGIN IMMEDIATE and retry regression retained. No WAL mode change or new writer service. |
| Regression/performance tests | Synthetic SQL regression checks migration, pagination, native/booked totals, scoped settlement FX, immutable entries and backup integrity; PHP/HTTP regression workflow uses locked dependencies and PHP 8.1. |

## Measurements

From an in-memory SQLite synthetic fixture of 20,000 documents, 80,000+ entries and 5,001 parties:

- Branch-scoped recent documents, median of seven: 2.125 ms before, 0.005 ms after. SQLite selects the new covering index rather than scanning reversal-null entries.
- 500 settled-profit party lookups: 2,087 ms before, 6.02 ms after. All rows identical.

These are query microbenchmarks, not production page-load or throughput promises. Run `python3 tests/read_performance.py` to repeat, and `php scripts/time-pages.php` on a private staging copy before and after upgrade. No live financial data was used.

## Review gate

The development sandbox has Python SQLite but no PHP CLI or Composer. SQL regression passed locally; the PHP/HTTP/upgrade suite must pass in GitHub Actions or a PHP 8.1 staging environment before merge. No live deployment or migration was performed. Standard upgrade backs up before migrations; index creation may take time on a large database, so run in a low-activity window. Do not restore an old database just to remove indexes.
