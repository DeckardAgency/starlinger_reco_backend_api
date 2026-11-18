# RECO backend API

REST API for the Starlinger RECO spare-parts webshop, built with Symfony 6.4,
API Platform 4.1 and Doctrine ORM on MySQL. It is consumed by two frontends that
live in separate repositories: the admin app and the customer webshop.

## Requirements

- PHP 8.2 or newer (CI runs 8.3) with the extensions `ctype`, `iconv`, `intl`,
  `pdo_mysql`, `gd`, `zip`, `dom`, `simplexml`, `xmlreader`, `xmlwriter`,
  `fileinfo`, `sodium` and `openssl`. `composer.json` requires `ctype` and
  `iconv`; the others are the set the CI workflow installs.
- Composer 2
- MySQL 8.0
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
   - remove `MAILER_DSN`, `CLIENT_APP_URL`, `DEFAULT_URI`, `ORDER_ADMIN_EMAIL`
     and `ORDER_SENDER_EMAIL` to keep the localhost defaults from `.env`, or set
     them to your own values
   - `DHL_API_KEY` may stay empty; carrier tracking then returns nothing

   `APP_SECRET` must be set on a server. In the `dev` environment `.env.dev`
   supplies a development value.

3. Generate the JWT keypair (written to `config/jwt/`, which is gitignored):

   ```bash
   php bin/console lexik:jwt:generate-keypair
   ```

4. Create the database and the schema:

   ```bash
   php bin/console doctrine:database:create --if-not-exists
   php bin/console doctrine:schema:create
   php bin/console messenger:setup-transports
   php bin/console doctrine:migrations:version --add --all --no-interaction
   ```

   A fresh database is built from the entity mapping with
   `doctrine:schema:create`, as the CI workflow does. The committed migrations
   cannot build the schema from an empty database, so they are marked as
   executed with `doctrine:migrations:version --add --all`. From then on, apply
   new migrations with:

   ```bash
   php bin/console doctrine:migrations:migrate
   ```

   Do not use `doctrine:schema:update`: it does not work with the current
   DBAL and MySQL combination.

   `messenger:setup-transports` creates the queue table. The default transport
   DSN has `auto_setup=0`, so the table is not created on first use.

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
- `scheduler_tracking` runs the schedule defined in
  `src/Scheduler/TrackingScheduleProvider.php`: carrier tracking refresh
  (interval from `TRACKING_REFRESH_INTERVAL`, default 2 hours) and the daily
  security token cleanup.
- Messages that fail after three retries land in the `failed` transport.
  Inspect them with `php bin/console messenger:failed:show`.

Seed development data:

```bash
php bin/console app:create-test-users      # admin, client admin and customer accounts
php bin/console app:load-test-data         # master data, a test client, products
php bin/console app:create-agent-fixtures  # client-agent demo companies and users
```

`app:create-test-users` and `app:create-agent-fixtures` use a development
default password unless `--password` is given. With `APP_ENV=prod` they refuse
to run without an explicit `--password` that differs from the development
default, and `app:load-test-data` does not run at all. See each command's
`--help` for the options.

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
DATABASE_URL="mysql://<user>:<password>@127.0.0.1:3306/starlinger_reco?serverVersion=8.0&charset=utf8mb4"
```

CI sets `DATABASE_URL` as an environment variable instead. Prepare the test
database once:

```bash
APP_ENV=test php bin/console doctrine:database:create --if-not-exists
APP_ENV=test php bin/console doctrine:schema:create
APP_ENV=test php bin/console messenger:setup-transports
APP_ENV=test php bin/console app:create-agent-fixtures
```

The tests create and delete their own fixtures. The agent fixtures are loaded
because `ClientAgentApiTest` is skipped without them. The JWT keypair from the
setup must exist.

CI (`.github/workflows/ci.yml`) runs the same steps against MySQL 8.0, plus
`composer audit`, `lint:container`, `lint:yaml config`,
`doctrine:schema:validate --skip-sync`, a secret scan and a check that no
database dump is tracked.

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
    the access cookie `BEARER` (24 hours) and a refresh cookie (30 days, sent
    only to `/api/token/refresh`). The token is not in the response body.
  - `GET /api/me` returns the current user with roles and client. The
    `client` object carries `purchaseLimit` and `amountSpent` (budget) and
    `maxActiveUsers` (`null` means unlimited) with `activeUsersCount` (user
    limit).
  - `POST /api/token/refresh` sets a new `BEARER` cookie and a new refresh
    cookie, like the login, and answers `204` without a body. Refresh tokens
    are single use. A call without a valid refresh token answers `401`.
  - `POST /api/logout` clears both cookies and revokes the user's refresh
    tokens.
  - Non-browser clients may send the access token as
    `Authorization: Bearer <token>`.
- Unsafe requests that carry the `BEARER` cookie must come from an origin
  matched by `CORS_ALLOW_ORIGIN` (`src/EventSubscriber/CsrfOriginSubscriber.php`).
- The API documentation is public at `/api/v1/docs` (Swagger UI; add
  `?ui=re_doc` for ReDoc).
- `GET /health` is public. It returns `200` with
  `{"status":"ok","db":true,"failedMessages":<n>}` when the database answers
  and `503` otherwise.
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
- `POST /api/v1/orders/{id}/tracking/refresh` answers `502` when the carrier
  cannot be reached or does not return tracking data.
- Discounts, product discounts, delivery and packaging prices, fuel
  surcharges and import manuals are readable by `ROLE_ADMIN` only. Customers
  get their prices through the product and client product endpoints.

## Roles

Defined in `src/Security/Roles.php` and enforced in
`config/packages/security.yaml` and on the API resources.

| Role | Meaning |
|------|---------|
| `ROLE_USER` | Authenticated, nothing more. Every user has it. An account needs at least one of the roles below. |
| `ROLE_CLIENT` | Webshop customer: cart, orders, addresses and support tickets of the own company. |
| `ROLE_CLIENT_ADMIN` | Customer who also manages the users and invitations of the own company. |
| `ROLE_USER_CLIENT_AGENT` | User of an agent company; orders on behalf of the client companies that company manages. |
| `ROLE_FINANCE` | Receives the order e-mails of the own company. Reads the orders of the own company; cannot place, draft or submit orders. |
| `ROLE_ADMIN` | Starlinger staff: master data, pricing, all clients and orders, exports. |

## Configuration reference

Defaults are in `.env`; `.env.local.dist` is the template for a server.

| Variable | Meaning |
|----------|---------|
| `APP_ENV` | Symfony environment: `dev`, `test` or `prod`. |
| `APP_SECRET` | Framework secret, unique per environment. |
| `DEFAULT_URI` | Base URL for links generated outside a request (console, worker). |
| `DATABASE_URL` | Connection to the application database. |
| `LEGACY_DATABASE_URL` | Connection to the legacy shop database. Used only by `app:import-production` and `app:investigate-production`. |
| `JWT_SECRET_KEY`, `JWT_PUBLIC_KEY` | Paths of the JWT keypair. |
| `JWT_PASSPHRASE` | Passphrase of the JWT private key. |
| `JWT_COOKIE_SECURE` | Whether the auth cookies carry the `Secure` flag. Must be `true` over https. |
| `CORS_ALLOW_ORIGIN` | Regular expression of the frontend origins allowed to call the API. In `prod` it must be set in `.env.prod.local` or as an environment variable (see Deployment notes). |
| `MESSENGER_TRANSPORT_DSN` | Transport of the `async` queue. |
| `MAILER_DSN` | Outgoing mail server. |
| `LOCK_DSN` | Store used by the lock component. |
| `CLIENT_APP_URL` | Public URL of the webshop. Used in e-mail links and in the `deepLink` fields. |
| `ORDER_ADMIN_EMAIL` | Recipient of order and support notifications. |
| `ORDER_SENDER_EMAIL` | Sender address of outgoing e-mail. |
| `SUPPORT_EMAIL`, `SUPPORT_PHONE` | Optional. Support contact printed in customer e-mails. |
| `DHL_API_KEY`, `DHL_API_BASE_URL` | DHL shipment tracking API. |
| `TRACKING_REFRESH_INTERVAL` | How often the scheduler polls carriers, as a relative date string. |
| `WKHTMLTOPDF_PATH` | Path of the wkhtmltopdf binary. |

## Deployment notes

- Run with `APP_ENV=prod`. Secrets (`APP_SECRET`, `JWT_PASSPHRASE`, database and
  mail credentials, `DHL_API_KEY`) come from `.env.local` on the server or from
  real environment variables; none are committed. Host names and paths are set
  by the hosting environment.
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
