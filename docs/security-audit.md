# Accounting security review

Scope: source review of compat/php81, synthetic regression data, and CI; not a production penetration test or certification. No hosting change, new service, or added dependency. Composer resolution updated 20 existing packages without adding or removing package identities. The initial lockfile audit identified 37 advisories across 11 packages; the updated versions returned zero known advisories in CI. Existing accounting and Arabic/English UI remain intact.

| Check | Review and action |
| --- | --- |
| Authentication | Existing Symfony security, CSRF and login throttling; generic reset responses, IP rate limit (10 per five minutes), per-account cooldown. |
| API keys | No external payment/API secret needed for the reviewed workflows; keep environment files and private keys out of Git/public. |
| Database security | Prepared queries, private SQLite path, deny public database/backup downloads; confirm hosting docroot and permissions. |
| SQL injection | Parameterized values and controlled dynamic query fragments; existing regression coverage. |
| Price manipulation | Server-side integer-minor-unit calculations, balanced entries/rates, request idempotency; recheck approval limit inside write lock. |
| Broken access control | Existing role and branch checks; private imports now bind both owner and branch. |
| IDOR/BOLA | Existing branch-scoped record lookups; stage tokens are not authorization alone. |
| Mass assignment | Explicit server-side field handling and role checks, no generic model mass assignment. |
| XSS | Twig escaping; hex-escape JSON embedded in script and neutralize spreadsheet formulas in export; baseline CSP without blocking existing inline UI. |
| CSRF | Existing form CSRF checks and same-origin form policy. |
| Session hijacking | Enable strict session mode; existing Symfony session handling; private no-store responses. Confirm production HTTPS and cookie attributes. |
| Token storage | Hashed, single-use, expiring reset tokens; password changes revoke outstanding reset links; reset referrer suppressed. |
| Webhook verification | Not applicable to this accounting repository: no webhook endpoint identified. |
| File upload | CSV-only workflow; maximum 20 files, 10 MB each, 20 MB combined; owner/branch, expiry, lock and private permissions. |
| Cloud storage | No cloud storage API identified; existing optional off-site backup, confirm destination permissions and encryption. |
| Prompt injection | No LLM feature identified; not applicable. |
| AI agent permissions | No application AI agents identified; not applicable. |
| Password hashing | Existing bcrypt; reject NUL-containing passwords and preserve hash verification. |
| Debug mode | Keep APP_ENV=prod and APP_DEBUG=0 on hosting; do not expose error logs or environment. |
| Git history | Add targeted full-history filename and credential-pattern regression; not a comprehensive secrets scanner. Rotate verified exposed secrets; do not rewrite history automatically. |

Additional safeguards: commit approval state, posting, and approval audit together; no-store dynamic pages/exports; refuse backup targets inside public directory; preserve historical ledger, audit and backup/restore workflows. Existing private import previews without owner metadata must be uploaded again; stages expire after one hour and expired previews are cleaned on the next staging upload.

## Deployment review

- PHP 8.1 upstream security maintenance ended in December 2025. Verify extended host support or plan a tested migration to a supported runtime; this change deliberately retains existing PHP compatibility.
- Confirm the actual web root is public/, HTTPS is enforced, SQLite and backups remain outside it, server logs containing password-reset URLs are restricted, and session cookie Secure/HttpOnly/SameSite settings are correct.
- The Composer advisory check now blocks regressions when known vulnerable packages are locked. The targeted history scan is a separate required check. A clean scan covers only known advisories at the time of testing.
- Keep cPanel/GitHub MFA enabled; application MFA is not introduced here. A full browser penetration test and live access-control review remain separate.
- Existing encrypted off-site backup option is preserved; verify restore and permissions. If using AES-CBC backup encryption, independently authenticate backups or migrate to authenticated encryption in a separate tested change.
- Before deployment, take and verify a restorable backup; run the normal migration, which adds the password-reset revocation trigger and throttle table without changing financial rows.
