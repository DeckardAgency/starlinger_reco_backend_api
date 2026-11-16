# Suppliers and third parties — RECO webshop

> **Status: Draft — not yet approved by <owner>.** Written for the development agency and
> the customer's IT contact. Every `TODO(owner)` cell must be filled in before this
> document is adopted.

This is the list of outside parties the RECO applications depend on or send data to. It
was made by searching the three repositories (backend, admin app, webshop) for external
hosts and credentials. Review it once a year and whenever an integration is added.

- TODO(owner): who owns this list and reviews it (proposal: yearly, and with every new integration).
- TODO(owner): for each supplier that processes personal data, whether a data processing agreement (DPA) is needed and signed.

## 1. Suppliers that receive data or run the system

| Supplier | Used for | Data it receives | Where it is configured | Contract / DPA status | Contact |
|----------|----------|------------------|------------------------|-----------------------|---------|
| **Hosting provider** (the Ubuntu server running nginx, PHP-FPM, MySQL, `reco-ssr`, `reco-messenger`) | Runs all three applications | Everything: database, uploaded files, logs, JWT keys, secrets in `.env.local`, backups stored on the server | Not in the repositories. Hostnames appear in `src/environments/environment.prod.ts` and `environment.staging.ts` of both frontends | TODO(owner): provider name, contract, DPA, data centre location | TODO(owner) |
| **DHL — Shipment Tracking API** (`https://api-eu.dhl.com`) | Reading tracking status of shipped orders (scheduler in `reco-messenger`, and manual refresh) | The tracking number of the shipment and our API key. No customer names or addresses | `DHL_API_KEY`, `DHL_API_BASE_URL` in `.env` / `.env.local`; `config/services.yaml`; `src/Service/Carrier/DhlClient.php` | TODO(owner) | TODO(owner) |
| **DHL Express — MyDHL API** (`https://express.api.dhl.com/mydhlapi/`) | Booking shipments and creating labels. **Not part of this branch** — it is in the DHL Express work (`feature/dhl-express`) and applies once that is deployed | Shipper and receiver company, contact name, e-mail, phone and postal address; shipment contents and declared value (customs data); our account number | `DHL_EXPRESS_API_URL`, `DHL_EXPRESS_USERNAME`, `DHL_EXPRESS_PASSWORD`, `DHL_EXPRESS_ACCOUNT_NUMBER` in `.env.local`; `src/Service/Carrier/MyDhl/`; labels stored in `var/storage/dhl-labels/` | TODO(owner): DHL Express account contract; DPA / DHL as independent controller | TODO(owner) |
| **SMTP relay** (outgoing e-mail) | Order confirmations and status changes, order information requests, tracking updates, user invitations, password-reset links, support tickets | Recipient e-mail addresses and the full content of every e-mail: names, order details, reset and invitation links | `MAILER_DSN` in `.env.local` (`config/packages/mailer.yaml`). Sender and admin addresses: `ORDER_SENDER_EMAIL`, `ORDER_ADMIN_EMAIL` | TODO(owner): which provider the relay is; contract; DPA | TODO(owner) |
| **Google Fonts** (`fonts.googleapis.com`, `fonts.gstatic.com`) | Fonts loaded by the browser in both frontends | The visitor's IP address and browser details go to Google on page load. No application data | `src/index.html` in the admin app and in the webshop; allowed in the admin app's CSP (`src/index.html`) and the webshop's CSP (`server.ts`) | TODO(owner): decide whether to self-host the fonts instead (removes this supplier and the data transfer) | TODO(owner) |
| **GitHub** (github.com) | Source code hosting, pull requests, CI (GitHub Actions), Dependabot | Source code of the three applications and CI logs. No customer data and no secrets, as long as the rules in `SECURITY.md` are followed | Git remote `origin`; `.github/workflows/ci.yml`, `.github/dependabot.yml` in each repository | TODO(owner): which organisation owns the repositories; plan; who are the admins; is two-factor login enforced | TODO(owner) |

## 2. Other outside hosts found in the code

These receive no application data, but they are dependencies and are listed so nothing is
missed.

| Host | Where | What happens | Action |
|------|-------|--------------|--------|
| `via.assets.so` | Webshop, `src/app/utils/format-utils.ts` (fallback image when a product has no picture) | The visitor's browser requests a placeholder image from this host if the CSP allows it; the host sees the visitor's IP address | TODO(owner): replace with an image file shipped with the webshop |
| `placehold.co`, `picsum.photos` | Webshop, `src/app/features/ui-kit-docs/` (internal component showcase) | Demo images on a developer page | TODO(owner): confirm the page is not reachable for customers, or remove the images |
| Carrier tracking pages (dhl.com, ups.com, fedex.com, tracking.dpd.de, gls-group.eu) | Backend, `src/Entity/Order.php` | Links shown to the customer; the tracking number is in the link. Data is sent only when the customer clicks | None |
| Packagist (`composer install`) and the npm registry (`npm ci`) | Build time, on developer machines, CI and the server | Download of open-source dependencies. Versions are pinned in `composer.lock` / `package-lock.json`; `composer audit` and `npm audit` run in CI | None |
| gitleaks release download (github.com) | `.github/workflows/ci.yml` | CI downloads the scanner; the file is checked against a pinned SHA-256 | Update version and checksum by hand |
| `wkhtmltopdf` | Server binary, `WKHTMLTOPDF_PATH` (`config/packages/knp_snappy.yaml`) | Local program, no data leaves the server. Listed because it must be installed and patched on the server | TODO(owner): who updates server packages, and how often |

## 3. Not found in the code

No analytics, tag manager, payment provider, CDN, error-tracking service, captcha or chat
widget is called by the three applications at the time of writing. If one is added, add it
to section 1 first.

A second database connection named `legacy` (`LEGACY_DATABASE_URL`,
`config/packages/doctrine.yaml`) is used only by the one-off import commands
(`app:import-production`, `app:investigate-production`). It is not a supplier, but it is
a path to the old production data.

- TODO(owner): confirm that `LEGACY_DATABASE_URL` on the server does not point at a reachable database any more, or remove the credentials.

## 4. For each supplier in section 1, record

- TODO(owner): what happens to the shop if this supplier is down for a day, and the workaround (for example: DHL down — tracking is stale, orders still work; SMTP down — e-mails queue up and show as `failedMessages` on `/health`).
- TODO(owner): how the supplier tells us about its own security incidents, and who receives that message (feeds into `incident-response.md`).
- TODO(owner): where the credentials for the supplier's control panel are kept, and who has access.
