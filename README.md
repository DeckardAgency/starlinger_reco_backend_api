# RECO backend API

REST API for the Starlinger RECO spare-parts webshop, built with Symfony 7.4,
API Platform 4.4 and Doctrine ORM on MySQL. It is consumed by two frontends that
live in separate repositories: the admin app and the customer webshop.

## Requirements

- PHP 8.2 or newer (CI runs 8.3) with the extensions `ctype`, `iconv`, `intl`,
  `pdo_mysql`, `gd`, `zip`, `dom`, `simplexml`, `xmlreader`, `xmlwriter`,
  `fileinfo`, `sodium` and `openssl`. `composer.json` requires `ctype` and
  `iconv`; the others are the set the CI workflow installs.
- Composer 2
- MySQL 8.4 (LTS)
- `wkhtmltopdf`, used to render order PDFs. Its path is set with
  `WKHTMLTOPDF_PATH`.
- An SMTP server for outgoing mail. The development default is a local mail
  catcher on port 1025.

## Local setup

1. Install the dependencies:

   ```bash
   composer install
   ```

2. Create `.env.local` from the template:

   ```bash
   cp .env.local.dist .env.local
   ```

   The template is written for a server. For local development edit the copy:

   - set `APP_ENV` to `dev`
   - set `JWT_PASSPHRASE` (any value; the keypair in step 3 is generated with it)
   - set `DATABASE_URL` to your local MySQL
   - set `JWT_COOKIE_SECURE` to `false` when you work over plain http
   - remove `MAILER_DSN`, `CLIENT_APP_URL`, `ADMIN_APP_URL`, `DEFAULT_URI`,
     `ORDER_ADMIN_EMAIL` and `ORDER_SENDER_EMAIL` to keep the localhost defaults
     from `.env`, or set them to your own values
   - remove the `DHL_EXPRESS_*` and `ERP_*` lines to keep the defaults from
     `.env`: empty DHL credentials and `ERP_SEND_MODE=off`. DHL booking is then
     unavailable, the tracking refresh is skipped and no order is sent to the
     ERP

   `APP_SECRET` must be set on a server. In the `dev` environment `.env.dev`
   supplies a development value.

3. Generate the JWT keypair (written to `config/jwt/`, which is gitignored):

   ```bash
   php bin/console lexik:jwt:generate-keypair
   ```

4. Create the database and the schema:

   ```bash
   php bin/console doctrine:database:create --if-not-exists
   php bin/console doctrine:migrations:migrate
   ```

   The migrations build an empty database completely: every table, the queue
   table and the order number counter. CI checks that the result is exactly
   the schema the entity mapping describes. Run the same command after every
   update. See [Database migrations](#database-migrations).

   Do not use `doctrine:schema:update`: it does not work with the current
   DBAL and MySQL combination.

### Database migrations

- `Version20261117130000` is a baseline. It replaced the 18 migrations up to
  `Version20261117120000`, which started from the UUID schema of February 2026
  and could not build an empty database (the move to integer ids was made by
  hand). On an empty database it creates the whole schema; on an existing one
  it changes nothing and is only recorded. An existing database must already
  have `Version20261117120000`; an older one is refused. Bring it up to date
  first with the migration files from before the baseline (git history of
  `migrations/`).
- On a database built by the old migrations, `doctrine:migrations:migrate`
  warns that 18 previously executed migrations are not registered. That is
  expected. Once no branch with the old files is in use any more, remove
  their records:

  ```bash
  php bin/console dbal:run-sql "DELETE FROM doctrine_migration_versions WHERE SUBSTRING_INDEX(version, 'Version', -1) < '20261117130000'"
  ```

- `Version20261208140000` adds the unique index on `user.username` (the
  username is a login name). If two accounts share a username, it stops and
  changes nothing. Find them, give each account its own username or none (in
  the admin app, or set it to `NULL`), tell the people concerned, and run the
  migration again:

  ```bash
  php bin/console dbal:run-sql "SELECT username, COUNT(*) FROM user WHERE username IS NOT NULL AND TRIM(username) <> '' GROUP BY username HAVING COUNT(*) > 1"
  ```

- `Version20261213140000` makes the two foreign keys of
  `client_agent_managed_clients` delete a company's agent links with the
  company, as mapped. Only a database whose table was built from the mapping
  before it said so lacks this (the grafit test server); elsewhere nothing is
  changed.
- A change to an entity needs a migration in the same commit. The CI step
  "Check that the migrations built the mapped schema" fails otherwise.

## Running

Start the API on port 8000, the port the `.env` defaults assume:

```bash
php -S 127.0.0.1:8000 -t public
```

The Symfony CLI works as well (`symfony server:start --port=8000`).

Start the Messenger worker in a second terminal:

```bash
php bin/console messenger:consume async scheduler_tracking
```

- `async` carries all e-mail: order notifications, invitations, password
  resets and support tickets. Without a running worker no e-mail is sent.
  It also carries the handoff of placed orders to the ERP (see
  [ERP handoff](#erp-handoff-abas)).
- `scheduler_tracking` runs the schedule defined in
  `src/Scheduler/TrackingScheduleProvider.php`: carrier tracking refresh
  (interval from `TRACKING_REFRESH_INTERVAL`, default 2 hours) and the daily
  security token cleanup. Tracking is read from DHL Express with the
  `DHL_EXPRESS_*` credentials; without them the refresh does nothing.
- Messages that fail after three retries land in the `failed` transport.
  Inspect them with `php bin/console messenger:failed:show`.

Seed development data:

```bash
php bin/console app:create-test-users      # admin, client admin and customer accounts
php bin/console app:load-test-data         # master data, a test client, products
php bin/console app:create-agent-fixtures  # client-agent demo companies and users
```

`app:create-test-users` and `app:create-agent-fixtures` create missing accounts
only; an existing account is never changed. They use a development default
password only with `APP_ENV` exactly `dev` or `test`. In any other environment
(a missing `APP_ENV` included) they refuse to run without an explicit
`--password` that differs from the development default, print no password, and
`app:load-test-data` does not run at all.

`app:import-production` creates no accounts of its own. Imported users without a
legacy password hash get the development default in `dev` and `test` and a
random password elsewhere (they set their own with "forgot password"). The import
empties the database before it refills it: outside `dev` and `test` it needs
`--force`, a full run asks for the database name, and in `prod` it runs only at
a terminal. See each command's `--help` for the options.

## Tests

```bash
APP_ENV=test php -d memory_limit=1G bin/phpunit
```

The suite does not fit in PHP's default memory limit, hence the `1G`.

In the test environment Doctrine appends `_test` to the database name
(`config/packages/doctrine.yaml`), so a `DATABASE_URL` that names
`starlinger_reco` makes the tests use `starlinger_reco_test`. `.env.local` is
not read in the test environment and the `DATABASE_URL` in `.env.test` holds
placeholder credentials, so create `.env.test.local` (gitignored) with the
login of your local MySQL:

```bash
DATABASE_URL="mysql://<user>:<password>@127.0.0.1:3306/starlinger_reco?serverVersion=8.4.0&charset=utf8mb4"
```

CI sets `DATABASE_URL` as an environment variable instead. Prepare the test
database once:

```bash
APP_ENV=test php bin/console doctrine:database:create --if-not-exists
APP_ENV=test php bin/console doctrine:migrations:migrate --no-interaction
APP_ENV=test php bin/console app:create-agent-fixtures
```

The tests create and delete their own fixtures. The agent fixtures are loaded
because `ClientAgentApiTest` is skipped without them. The JWT keypair from the
setup must exist.

No test calls DHL or the ERP middleware. `.env.test` sets `ERP_SEND_MODE=on`
with a middleware address that does not exist, and the DHL and ERP tests
replace the HTTP client with canned answers.

CI (`.github/workflows/ci.yml`) runs the same steps against MySQL 8.4, plus
`composer audit`, `lint:container`, `lint:yaml config`,
`doctrine:schema:validate --skip-sync`, a secret scan and a check that no
database dump is tracked.

`composer audit` fails on a known vulnerability. An abandoned package is listed
in its output but does not fail it (`config.audit.abandoned` in `composer.json`):
`doctrine/common` is required by `api-platform/doctrine-common` and has no
replacement. A finding of the secret scan that was read and is not a secret
goes into `.gitleaksignore` with a line saying what it is; a real secret is
replaced on the server and removed from the code instead.

## API basics

- Resources are served under `/api/v1`.
- The format is JSON-LD only: send and accept `application/ld+json`. `PATCH`
  requests use `application/merge-patch+json`.
- Resources are changed with `PATCH`. No resource offers `PUT`.
- A request that cannot be read (broken JSON, a value of the wrong type)
  answers `400`. A readable request with invalid values answers `422` with a
  `violations` list (`propertyPath`, `message`).
- Collections are paginated (`page`, `itemsPerPage`, 30 by default, at most
  100). The items are in `member`, the count in `totalItems`.
- Authentication uses HttpOnly cookies:
  - `POST /api/login_check` with `{"username": "...", "password": "..."}`.
    `username` accepts the e-mail address or the username. The response sets
    the access cookie `BEARER` (15 minutes) and a refresh cookie (30 days, sent
    only to `/api/token/refresh`). The token is not in the response body.
  - `GET /api/me` returns the current user with roles and client. The
    `client` object carries `purchaseLimit` and `amountSpent` (budget) and
    `maxActiveUsers` (`null` means unlimited) with `activeUsersCount` (user
    limit).
  - `POST /api/token/refresh` sets a new `BEARER` cookie and a new refresh
    cookie, like the login, and answers `204` without a body. Refresh tokens
    are single use. A call without a valid refresh token answers `401`.
  - `POST /api/token/refresh/logout` clears both cookies and revokes the
    user's refresh tokens. It lies below the refresh cookie's path and needs no
    valid access token, so it also ends a session whose access token expired;
    it answers `200` whether or not a session was found.
  - Non-browser clients may send the access token as
    `Authorization: Bearer <token>`.
- Unsafe requests that carry the `BEARER` cookie must come from an origin
  matched by `CORS_ALLOW_ORIGIN` (`src/EventSubscriber/CsrfOriginSubscriber.php`).
- The API documentation is public at `/api/v1/docs` (Swagger UI; add
  `?ui=re_doc` for ReDoc).
- `GET /health` is public. It returns `200` with
  `{"status":"ok","db":true,"failedMessages":<n>,"erpAttention":<n>}` when the
  database answers and `503` otherwise. `erpAttention` counts the placed orders
  that need a person before they reach abas (failed, rejected, or waiting
  longer than 30 minutes). `oldestWaitingMessageSeconds` is how long the oldest
  due message has waited for the worker. `status` is `degraded` while either
  count is above 0 (a failed message is usually a mail that could not be
  delivered for about three hours, see `messenger.yaml`) or a message waited
  more than five minutes (the worker is not running); monitoring should alert
  on anything but `"status":"ok"`.
- Uploaded files are served from `/uploads/` under `public/`.
- Ordering (`POST /orders`, `/orders/checkout`, `/orders/{id}/save-draft`,
  `/orders/{id}/submit`, `PATCH /orders/{id}`) needs an ordering role: see
  `Roles::SHOP`. An order line needs a product and a quantity from 1 to
  999999; the quantity is rounded up to the product's order step and may not
  exceed its order limit.
- `GET /api/v1/orders` filters: `isDraft`, `isArchived`, `status`,
  `createdAt[after|before]`, `user.client.code`, `orderNumber` and `search`
  (order number, customer reference, client name). The Excel export
  (`/api/v1/orders/export/excel`) takes the same `isDraft`, `isArchived`,
  `status`, `orderNumber` and `user.client.code` and contains the orders the
  caller may see in the list.
- A numeric id in a URL must be plain digits. Anything else (`1.5`, `1abc`)
  answers `404`.
- `POST /api/v1/orders/{id}/tracking/refresh` answers `502` when the carrier
  cannot be reached or does not return tracking data.
- An order lists its documents in `documents` (`id`, `type`, `createdAt`,
  `url`). A document is downloaded as PDF at
  `GET /api/v1/orders/{id}/documents/{documentId}` by whoever may read the
  order; everyone else gets `404`, as for an order that does not exist.
- `GET /api/v1/delivery-cost/calculate` (`countryId`, `weight`,
  `deliveryTypeId`) returns the delivery charge for any authenticated user
  (see [Order numbers and delivery charge](#order-numbers-and-delivery-charge)).
- DHL shipments (`/api/v1/dhl_shipments`, `/api/v1/orders/{id}/dhl-shipments`)
  and the ERP state of an order (`/api/v1/orders/{id}/erp`) are for
  `ROLE_ADMIN` only.
- Discounts, product discounts, delivery and packaging prices, fuel
  surcharges and import manuals are readable by `ROLE_ADMIN` only. Customers
  get their prices through the product and client product endpoints.

## Roles

Defined in `src/Security/Roles.php` and enforced in
`config/packages/security.yaml` and on the API resources.

| Role | Meaning |
|------|---------|
| `ROLE_USER` | Authenticated, nothing more. Every user has it. An account needs at least one of the roles below; with none of them it cannot log in. |
| `ROLE_CLIENT` | Webshop customer: cart, orders, addresses and support tickets of the own company. |
| `ROLE_CLIENT_ADMIN` | Customer who also manages the users and invitations of the own company. |
| `ROLE_USER_CLIENT_AGENT` | User of an agent company; orders on behalf of the client companies that company manages. |
| `ROLE_FINANCE` | Receives the order e-mails of the own company and nothing else: an account with only this role cannot log in. It is created without a password and is never invited. Together with a shop role the account logs in with that role's rights. |
| `ROLE_ADMIN` | Starlinger staff: master data, pricing, all clients and orders, exports. |

Which orders a user sees is decided in one place, `src/Security/OrderVisibility.php`
(order list and detail, PDF, Excel export, dashboard). An order stores the company it
belongs to when it is placed (the customer an agent ordered for, otherwise the placing
user's company) and the company of the user who placed it. A user sees the orders of
their company; an agent company also sees the orders it placed for a customer while it
still manages that customer. Drafts are personal: only the user who created a draft
(and Starlinger admins) sees, changes, submits or deletes it. Moving a user to another
company moves none of their orders, and a placed order cannot be moved to another company.

## DHL Express booking

Admins book DHL Express shipments for an order through the MyDHL API
(`src/Service/Carrier/MyDhl/`). All endpoints need `ROLE_ADMIN`.

- `GET /api/v1/orders/{id}/dhl-shipment/prefill` returns the booking data
  taken from the order: shipper (the warehouse of the delivery type), receiver
  (the order's shipping address), the DHL product, and the order lines for the
  customs declaration. It books nothing.
- `POST /api/v1/orders/{id}/dhl-shipments` books the shipment. Orders in
  process, paid or ready for shipment can be booked, one active shipment per
  order. The waybill number becomes the order's tracking number and the order
  moves to "ready for shipment". "Shipped" follows from DHL's pickup scan
  through the tracking refresh, or from the admin.
- `POST` and `DELETE /api/v1/dhl_shipments/{id}/pickup` book and cancel a
  courier pickup. `POST /api/v1/dhl_shipments/{id}/cancel` cancels the
  shipment as long as DHL has not scanned the parcel.
- `GET /api/v1/dhl_shipments` lists the shipments, including bookings DHL
  refused, with DHL's reason.
- The label, and the commercial invoice of a shipment that needs a customs
  declaration, are stored as PDF in `var/storage/dhl-labels/`, outside
  `public/`. They are served only by
  `GET /api/v1/dhl_shipments/{id}/documents/{type}`.
- A shipment between two countries that are not both in the EU needs a customs
  declaration: the HS code, country of origin and weight of every order line.
  HS code and country of origin are kept on the product. Starlinger's EORI
  number from `DHL_EXPRESS_SHIPPER_EORI` is sent with such a shipment when it
  is set.
- Shipper and receiver need a complete address with postal code, a contact
  name, an e-mail address and a phone number.
- `DHL_EXPRESS_API_URL` selects the DHL environment. The default is the MyDHL
  test URL, which books nothing real.
- Without the `DHL_EXPRESS_*` credentials booking answers with an error and
  the tracking refresh is skipped.

Check the credentials and the account of an environment with a read-only rates
call:

```bash
php bin/console app:dhl:check
```

See `--help` for the destination and weight options.

## ERP handoff (abas)

Placed orders are handed to Starlinger's ERP middleware, a queue in front of
abas (`src/Service/Erp/`). `ERP_SEND_MODE` switches the whole integration:

| Mode | What happens |
|------|--------------|
| `off` | Nothing is sent or stored. This is the default. |
| `log` | The message is built, checked and stored in the `erp_log` table. Nothing is sent. |
| `on` | The message is sent to the middleware. |

There is no abas test system: with `on` every placed order becomes a real abas
order. A test or staging server must stay on `off` or `log`.

- An order is queued when it is placed, whichever endpoint places it. The
  worker (`async`) sends it with `POST {ERP_MIDDLEWARE_URL}/cupo/shp0`. A
  failed send is repeated with growing pauses, from one minute up to four
  hours. After the last automatic attempt an admin resends the order, or
  `app:erp:send-pending` picks it up.
- `ORDER_ADMIN_EMAIL` gets a mail when the automatic attempts are used up, when
  an order cannot be turned into a valid message, and when abas rejects an
  order. The admin's order list shows such orders on the "Not in abas" tab. Who
  pressed "Send to ERP" is in the audit log (`erp.order_sent_manually`).
- An order is not sent while it has no numeric order number, the customer
  company has no abas customer number (client code), a product has no article
  number, or the delivery type has no remote code for the delivery line. The
  reason is stored on the order.
- The middleware answers through three callbacks. They need no login; every
  call must carry the header `X-Webhook-Token` with the value of
  `ERP_WEBHOOK_TOKEN`. A missing or wrong token answers `401`; when no token
  (or one shorter than 32 characters) is configured the callbacks answer
  `503`. Each address may call 120 times a minute (`429` above that). Refused
  calls are in the audit log as `webhook.rejected` with reason and address,
  accepted ones as `webhook.accepted`. Restrict the callbacks to the
  middleware's address in the web server as well.

  | Callback | Meaning |
  |----------|---------|
  | `GET` or `POST /webhook/ping` | Connection test. The call is logged. |
  | `POST /webhook/cupo/shp0` | Result: abas created the order (with its reference) or rejected it (with the reason). |
  | `POST /webhook/cupo/shp0/oc` | The order confirmation is ready. The backend downloads the PDF from the middleware (`ERP_CONFIRMATION_PATH`). |

  A processed message answers `200`, an unknown order `404`, a message that
  cannot be read `400`, and a confirmation that cannot be downloaded `502`.
  The middleware must call the https address directly: a redirect would turn
  the `POST` into a `GET`.
- The order confirmation is stored as PDF in `var/storage/order-documents/`,
  outside `public/`, and appears in the order's `documents`. A new order moves
  to "in process" and that status e-mail carries the PDF; an order that is
  already further along gets the PDF in an e-mail of its own.
- Admins see the state, the message and the log of an order at
  `GET /api/v1/orders/{id}/erp` and send it by hand with
  `POST /api/v1/orders/{id}/erp/send`.
- Every message sent and received is kept in the `erp_log` table.

Console commands:

```bash
php bin/console app:erp:send-pending          # send placed orders that have not reached the middleware
php bin/console app:support:protect-attachments  # once after the Dec 2026 update: move old ticket attachments out of public/uploads
php bin/console app:erp:fetch-confirmations   # fetch order confirmations the callback did not deliver
php bin/console app:erp:compare-legacy        # compare our messages with the ones the old webshop sent
```

`app:erp:send-pending` and `app:erp:fetch-confirmations` are meant for cron
(see Deployment notes). Both take `--dry-run`. `app:erp:compare-legacy` sends
nothing and needs `LEGACY_DATABASE_URL`.

## Order numbers and delivery charge

- A draft carries a provisional number that starts with `ORD-`. When the order
  is placed it gets a plain numeric order number from a counter
  (`src/Service/OrderNumberSequence.php`). The counter continues the series of
  the old webshop, because abas stores this number as the webshop order
  number. `app:import-production` moves the counter past the highest imported
  number.
- The delivery charge is calculated like the old webshop did
  (`src/Service/DeliveryCostCalculator.php`), once for the checkout and for
  the delivery line sent to abas:
  1. chargeable weight = product weight x the gross factor of the delivery
     type (1 when the type has none);
  2. the price of the weight tier in the DHL zone of the destination country,
     plus the tier's step price. A cart without weight has no transport price;
  3. x the fuel surcharge, plus the packaging price for the chargeable weight.
     The total is rounded up to a whole euro.
- The charge of an order is fixed when the order is first handed to the ERP,
  so later changes of the price lists do not alter a placed order.

## Configuration reference

Defaults are in `.env`; `.env.local.dist` is the template for a server.

| Variable | Meaning |
|----------|---------|
| `APP_ENV` | Symfony environment: `dev`, `test` or `prod`. |
| `APP_SECRET` | Framework secret, unique per environment. |
| `DEFAULT_URI` | Base URL for links generated outside a request (console, worker). |
| `DATABASE_URL` | Connection to the application database. |
| `LEGACY_DATABASE_URL` | Connection to the legacy shop database. Used only by `app:import-production` and `app:investigate-production`. |
| `AUTH_RESPONSE_FLOOR_MS` | Minimum answer time of `POST /api/auth/forgot-password` in milliseconds (default 400), so existing and missing accounts cannot be told apart by timing. |
| `JWT_SECRET_KEY`, `JWT_PUBLIC_KEY` | Paths of the JWT keypair. |
| `JWT_PASSPHRASE` | Passphrase of the JWT private key. |
| `JWT_COOKIE_SECURE` | Whether the auth cookies carry the `Secure` flag. Must be `true` over https. |
| `CORS_ALLOW_ORIGIN` | Regular expression of the frontend origins allowed to call the API. In `prod` it must be set in `.env.prod.local` or as an environment variable (see Deployment notes). |
| `MESSENGER_TRANSPORT_DSN` | Transport of the `async` queue. |
| `MAILER_DSN` | Outgoing mail server. |
| `LOCK_DSN` | Store used by the lock component. |
| `CLIENT_APP_URL` | Public URL of the webshop. Used in e-mail links and in the `deepLink` fields. |
| `ADMIN_APP_URL` | Public URL of the admin app. Used for the order link sent to the ERP. |
| `ORDER_ADMIN_EMAIL` | Recipient of order and support notifications. |
| `ORDER_SENDER_EMAIL` | Sender address of outgoing e-mail. |
| `SUPPORT_EMAIL`, `SUPPORT_PHONE` | Optional. Support contact printed in customer e-mails. |
| `DHL_EXPRESS_API_URL` | Base URL of the MyDHL API. The default is the test URL, which books nothing real. |
| `DHL_EXPRESS_USERNAME`, `DHL_EXPRESS_PASSWORD` | MyDHL API login (basic authentication). Quote the password in `.env.local` when it contains special characters. |
| `DHL_EXPRESS_ACCOUNT_NUMBER` | DHL Express shipper account. |
| `DHL_EXPRESS_SHIPPER_EORI` | Starlinger's EORI number, sent with shipments that need a customs declaration. |
| `DHL_EXPRESS_PAPERLESS_TRADE` | `true` once paperless trade is enabled on the DHL account: the commercial invoice is then sent electronically. Otherwise it is printed and attached to the parcel. |
| `TRACKING_REFRESH_INTERVAL` | How often the scheduler polls DHL for tracking updates, as a relative date string. |
| `ERP_SEND_MODE` | `off`, `log` or `on`. See [ERP handoff](#erp-handoff-abas). |
| `ERP_MIDDLEWARE_URL` | Base URL of the ERP middleware, for example `http://<middleware-host>:<port>`. |
| `ERP_WEBHOOK_TOKEN` | Shared secret the middleware sends in `X-Webhook-Token` with every callback. At least 32 characters; a shorter value (such as the template's placeholder) counts as not configured. |
| `ERP_CONFIRMATION_PATH` | Path on the middleware where the order confirmation PDF is downloaded, with the placeholders `{customerID}` and `{portalRefID}`. |
| `WKHTMLTOPDF_PATH` | Path of the wkhtmltopdf binary. |

## Deployment notes

- Run with `APP_ENV=prod`. Secrets (`APP_SECRET`, `JWT_PASSPHRASE`, database and
  mail credentials, the DHL Express login, `ERP_WEBHOOK_TOKEN`) come from
  `.env.local` on the server or from real environment variables; none are
  committed. Host names and paths are set by the hosting environment.
- Symfony loads `.env.prod` after `.env.local`, so the committed `.env.prod`
  overrides the server's `.env.local`. It sets `JWT_COOKIE_SECURE=true` and a
  `CORS_ALLOW_ORIGIN` that matches no origin. Every deployment must therefore
  set its allowed frontend origins in `.env.prod.local` (gitignored) or as a
  real environment variable, for example
  `CORS_ALLOW_ORIGIN='^https://(shop|admin)\.example\.com$'`. Until it does,
  browsers cannot call the API: CORS preflights fail and cookie-authenticated
  writes are rejected.
- In `prod` the auth cookies are `SameSite=None; Partitioned`, which requires
  https.
- Each environment has its own JWT keypair, generated on the server with
  `lexik:jwt:generate-keypair`.
- The worker (`messenger:consume async scheduler_tracking`) must run as a
  supervised service. `docs/security/` refers to it as `reco-messenger`.
  `GET /health` reports the number of failed messages.
- `public/uploads/` holds uploaded files and is not in git. It must be writable
  by PHP and included in backups.
- `var/storage/dhl-labels/` (DHL labels and commercial invoices) and
  `var/storage/order-documents/` (order confirmations from the ERP) are not in
  git either. PHP and the user the cron jobs below run as must be able to
  write them, the worker must be able to read them, and they must be included
  in backups.
- After setting the DHL Express credentials, run `php bin/console app:dhl:check`.
- When the ERP handoff is in use, run the two catch-up commands from cron, for
  example:

  ```cron
  */10 * * * * cd <backend-root> && php bin/console app:erp:fetch-confirmations -q
  */15 * * * * cd <backend-root> && php bin/console app:erp:send-pending -q || echo "app:erp:send-pending: orders could not be sent, see the Not in abas tab"
  ```

  `app:erp:send-pending` exits with a non-zero code when an order could not be
  sent; `-q` hides its table, so the `echo` gives cron something to mail.

  `app:erp:fetch-confirmations` asks the middleware for confirmations of
  orders that are with abas and have none yet (for 30 days after the order
  was sent, `--days`). `app:erp:send-pending` sends orders that are still
  pending or failed; an order is never sent twice. With `ERP_SEND_MODE=on` it
  sends for real, so schedule it only on the server that is meant to send
  orders to abas.
- The security audit log is written to `var/log/audit-YYYY-MM-DD.log` as JSON
  lines, one file per day, and 90 files are kept (`config/packages/monolog.yaml`).
- Expired password-reset tokens, finished invitations and expired refresh
  tokens are purged daily by the scheduler. The same job can be run by hand:

  ```bash
  php bin/console app:security:cleanup-tokens
  ```

  `--retention-days` (default 30) sets how long finished reset tokens and
  invitations are kept.
- Database dumps must never be committed. Enable the pre-commit hook once per
  clone with `git config core.hooksPath .githooks` (see `.githooks/README.md`).
- Security policy and reporting: [`SECURITY.md`](SECURITY.md). Operational
  procedures (incident response, backup and restore, suppliers):
  [`docs/security/`](docs/security/).
