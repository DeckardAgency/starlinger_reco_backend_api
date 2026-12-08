# Security

## Reporting a vulnerability

Send an email to **security@<owner-domain>** <!-- TODO(owner): replace with the real security contact -->.

Do not open a public issue and do not post details in pull requests or chat channels.

Please include:

- which application is affected (API, admin app, webshop) and the URL or endpoint
- the steps to reproduce, with the request and response if you have them
- what an attacker could do with it
- how to reach you for questions

Do **not** include real customer data in a report: no names, e-mail addresses, orders,
passwords, tokens or database extracts. Use a test account or describe the data instead.
If you came across real data while testing, say so, do not copy it, and stop there.

## What to expect (proposed, to be confirmed by the owner)

| Step | Target |
|------|--------|
| Acknowledgement of your report | within 3 working days |
| First assessment (confirmed or not, severity) | within 10 working days |
| Progress updates until the fix is deployed | at least every 10 working days |

## Supported version

Only the `dev` branch is supported: it is the branch that gets deployed. Fixes are made
on `dev` and deployed from there; older commits and feature branches receive no fixes.

## Handling secrets and data

Rules this repository follows. Pull requests that break them are rejected.

- **No database dumps in git.** Dumps contain password hashes, refresh tokens and
  personal data. `.gitignore` blocks dump file names, `.githooks/pre-commit` blocks them
  locally (enable once per clone: `git config core.hooksPath .githooks`), and the CI job
  "No database dumps in git" blocks them on every push and pull request.
- **No credentials in git.** The committed `.env` holds non-secret defaults only;
  `APP_SECRET`, `JWT_PASSPHRASE`, the DHL Express login (`DHL_EXPRESS_USERNAME`,
  `DHL_EXPRESS_PASSWORD`, `DHL_EXPRESS_ACCOUNT_NUMBER`) and `ERP_WEBHOOK_TOKEN` are
  blank there. Real values live in `.env.local` on the server (gitignored) or in real
  environment variables. `.env.local.dist` is the template and contains placeholders
  only.
- **JWT keys exist only on the servers.** `config/jwt/*.pem` is gitignored. Each
  environment generates its own keypair with `php bin/console lexik:jwt:generate-keypair`;
  CI generates a throwaway pair on every run.
- **Test credentials come from the environment.** The end-to-end suites read accounts
  from `E2E_*` environment variables. The seeding commands (`app:create-test-users`,
  `app:create-agent-fixtures`) fall back to a publicly known demo password only with
  `APP_ENV` exactly `dev` or `test`; anywhere else they need an explicit `--password`,
  and they never change an existing account. `app:import-production` creates no
  accounts of its own and gives users without a legacy hash a random password outside
  `dev` and `test`.
- **No secrets in logs.** The audit log (`var/log/audit-YYYY-MM-DD.log`) must never
  receive passwords, tokens or hashes (see `src/Service/AuditLogger.php`).
- Every push and pull request is scanned for secrets (gitleaks) and for vulnerable
  dependencies (`composer audit`) by `.github/workflows/ci.yml`.

Operational procedures (incident response, backup and restore, suppliers) are in
[`docs/security/`](docs/security/).
