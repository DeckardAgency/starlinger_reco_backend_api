# Suppliers and third parties: RECO webshop

> **Status: Draft, not yet approved by <owner>.** Written for the development agency and
> the customer's IT contact. Every `TODO(owner)` cell must be filled in before this
> document is adopted.

This is the list of outside parties the RECO applications depend on or send data to. It
covers the three repositories (backend, admin app, webshop). Review it once a year and whenever an integration is added.

- TODO(owner): who owns this list and reviews it (proposal: yearly, and with every new integration).
- TODO(owner): for each supplier that processes personal data, whether a data processing agreement (DPA) is needed and signed.

## 1. Suppliers that receive data or run the system

| Supplier | Used for | Data it receives | Where it is configured | Contract / DPA status | Contact |
|----------|----------|------------------|------------------------|-----------------------|---------|
| **Hosting provider** (the Ubuntu server running nginx, PHP-FPM, MySQL, `reco-ssr`, `reco-messenger`) | Runs all three applications | Everything: database, uploaded files, logs, JWT keys, secrets in `.env.local`, backups stored on the server | Not in the repositories. Hostnames appear in `src/environments/environment.prod.ts` and `environment.staging.ts` of both frontends | TODO(owner): provider name, contract, DPA, data centre location | TODO(owner) |
| **DHL Express MyDHL API** (`https://express.api.dhl.com/mydhlapi/`; the default address ending in `/test/` books nothing real) | Booking shipments, creating labels and customs invoices, booking and cancelling courier pickups, price lookups, and reading the tracking status of shipped orders (scheduler in `reco-messenger`, and manual refresh). Used only when the DHL Express login is set | For a booking: the shipper (Starlinger company name, warehouse contact person, address, e-mail, phone, EORI number when set) and the receiver (company name, contact name, postal address, e-mail, phone, VAT number); the order number and the reference entered by the admin; package weights and dimensions; content description and incoterm. For a shipment that needs a customs declaration also the line items (product name, unit price, quantity, HS code, country of origin, net weight), the declared value and the currency. For a pickup: the shipper details, time and place, and, when a pickup is cancelled, the name or e-mail address of the admin user. For a price lookup: city, postal code and country of both ends, and the weight. For tracking: the waybill number only. Every call carries our login; bookings, pickups and price lookups also our account number | `DHL_EXPRESS_API_URL`, `DHL_EXPRESS_USERNAME`, `DHL_EXPRESS_PASSWORD`, `DHL_EXPRESS_ACCOUNT_NUMBER`, `DHL_EXPRESS_SHIPPER_EORI`, `DHL_EXPRESS_PAPERLESS_TRADE` in `.env` / `.env.local`; `config/services.yaml`; `src/Service/Carrier/MyDhl/`; labels and shipment documents stored in `var/storage/dhl-labels/` | TODO(owner): DHL Express account contract; DPA / DHL as independent controller | TODO(owner) |
| **Starlinger's ERP middleware** (the "CUPO" queue in front of the abas ERP, run by Starlinger and reached on a private address, `http://<middleware-host>:<port>`) | Handing placed orders to abas and receiving the answer of abas and its order confirmation. Orders are sent only with `ERP_SEND_MODE=on`; `off` sends nothing, `log` builds and stores the message without sending it. There is no abas test system | Sent per order: the abas customer number of the ordering company, the order number, fixed Starlinger clerk and area manager codes and e-mail addresses, a link to the order in the admin app, and per line the article number, quantity, product name, net line total and unit weight, plus the delivery type code and the net delivery charge. No customer contact names, postal addresses or customer e-mail addresses. The outgoing calls carry no login. Coming back: the abas order reference or an error message (callback), and the order confirmation as a PDF, which contains prices and addresses | `ERP_SEND_MODE`, `ERP_MIDDLEWARE_URL`, `ERP_WEBHOOK_TOKEN`, `ERP_CONFIRMATION_PATH` in `.env` / `.env.local`; `config/services.yaml`; `src/Service/Erp/`; callbacks in `src/Controller/ErpWebhookController.php` (firewall `erp_webhook` in `config/packages/security.yaml`, every call checked against the `X-Webhook-Token` header); messages and answers kept in the `erp_log` table; PDFs stored in `var/storage/order-documents/` | TODO(owner): the middleware and abas are Starlinger's own systems: record who operates them and whether an agreement is needed | TODO(owner): operator of the middleware (also needed to change `ERP_WEBHOOK_TOKEN`) |
| **SMTP relay** (outgoing e-mail) | Order confirmations and status changes, tracking updates, user invitations, password-reset links, support tickets | Recipient e-mail addresses and the full content of every e-mail: names, order details, reset and invitation links | `MAILER_DSN` in `.env.local` (`config/packages/mailer.yaml`). Sender and admin addresses: `ORDER_SENDER_EMAIL`, `ORDER_ADMIN_EMAIL` | TODO(owner): which provider the relay is; contract; DPA | TODO(owner) |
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

- TODO(owner): what happens to the shop if this supplier is down for a day, and the workaround (for example: DHL down means no shipment can be booked and tracking is stale, but orders still work; the ERP middleware down means placed orders wait and are sent again later; SMTP down means e-mails queue up and show as `failedMessages` on `/health`).
- TODO(owner): how the supplier tells us about its own security incidents, and who receives that message (feeds into `incident-response.md`).
- TODO(owner): where the credentials for the supplier's control panel are kept, and who has access.
