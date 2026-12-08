# Backup and restore: RECO webshop

> **Status: Draft, not yet approved by <owner>.** Written for the development agency and
> the customer's IT contact. Every `TODO(owner):` line must be filled in before this
> document is adopted. Nothing in the repositories shows that a backup is running today.

- TODO(owner): confirm whether any backup exists today (hosting provider snapshot, cron job), where it is stored and who can restore it.

## 1. What must be backed up

Everything that cannot be rebuilt from git lives on the one application server. Paths are
relative to the backend root on the server (`<backend-root>`).

| # | What | Where | Why it matters |
|---|------|-------|----------------|
| 1 | Application database (MySQL 8.0) | The database named in `DATABASE_URL` in `.env.local` | Users, companies, products, prices, orders, support tickets, queued e-mails |
| 2 | Uploaded files | `public/uploads/` | Product images, documentation media, support ticket attachments (`media_directory` in `config/services.yaml`) |
| 3 | DHL shipping labels | `var/storage/dhl-labels/` | Labels and commercial invoices of the DHL Express booking; they contain customer addresses. The application creates the folder with the first booking, so it can be missing on a server that has not booked yet |
| 4 | Order documents | `var/storage/order-documents/` | Order confirmations (PDF) received from the abas ERP and offered to the customer for download; they contain prices and addresses. The database holds the file names, not the files. The application creates the folder with the first confirmation |
| 5 | JWT keypair | `config/jwt/private.pem`, `config/jwt/public.pem` | Signs logins. Exists only on the server, never in git. Without it everyone must log in again (no data is lost) |
| 6 | Environment files of the server | `.env.local`, `.env.prod.local`, and `.env.local.php` if it exists | Database password, `APP_SECRET`, `JWT_PASSPHRASE`, SMTP and DHL Express credentials, `ERP_WEBHOOK_TOKEN` and the address of the ERP middleware, allowed frontend origins |
| 7 | Security audit log | `var/log/audit-*.log` | 90 days of security events; evidence after an incident |

Not backed up, because it is rebuilt from git: application code, `vendor/`, `var/cache/`,
and both frontends (admin app, webshop).

- TODO(owner): server configuration that is not in git: nginx site files, the systemd units `reco-ssr` and `reco-messenger` (including their environment variables such as the SSR service's `APP_ORIGIN` / `API_ORIGIN`), TLS certificates, cron jobs. List the paths and add them to the backup, or record how they are recreated.

### Known constraint: the database backup is the only way back

The database schema **cannot currently be rebuilt from the committed migrations alone**:
on an empty database, migration `Version20260423210006` fails on a foreign key. An empty
schema can be created from the entity mapping (`doctrine:schema:create`), but that gives
empty tables. **If the database is lost and there is no usable dump, the data is gone.**
A tested database backup is therefore the single recovery path for this system.

## 2. Schedule and retention (proposals)

| What | Proposal | Confirmed |
|------|----------|-----------|
| Full backup of items 1 to 7 | Every night at 02:15 server time | TODO(owner) |
| Extra database dump | Before every deployment that changes the database | TODO(owner) |
| Local copies on the server | 14 days | TODO(owner) |
| Off-server copies | 30 daily + 12 monthly | TODO(owner) |
| Restore test | Every quarter (section 5) | TODO(owner) |

- TODO(owner): RPO: how much data may be lost at most (a nightly backup means up to 24 hours).
- TODO(owner): RTO: how long the shop may be down at most while it is restored.
- TODO(owner): retention must fit the owner's data protection rules (backups contain personal data, and deleted customers stay in old backups until those expire).
- TODO(owner): who checks every morning that the nightly backup ran, and how they are alerted when it did not.

## 3. Nightly backup script

Each file is encrypted with [`age`](https://github.com/FiloSottile/age) before it leaves
the server. The server holds only the **public** key, so someone who breaks into the
server cannot read older backups.

One-time setup:

1. On a trusted computer (not the server): `age-keygen -o reco-backup.key`. Put the line
   starting with `age1` (the public key) into `AGE_RECIPIENT` below. Keep
   `reco-backup.key` safe: **without it no backup can be restored.**
   - TODO(owner): where the private key is stored (two separate places, for example a password manager and a sealed printout) and who has access.
2. On the server: `sudo apt install age`.
3. Create `/root/.my.cnf` with mode `600`:

   ```ini
   [client]
   user=reco_backup
   password=...
   ```

   The MySQL user needs `SELECT, SHOW VIEW, TRIGGER, LOCK TABLES` on the application
   database, nothing more.
4. Save the script as `/usr/local/sbin/reco-backup.sh`, mode `700`, owner root.
5. Schedule it in `/etc/cron.d/reco-backup`:

   ```cron
   15 2 * * * root /usr/local/sbin/reco-backup.sh >> /var/log/reco-backup.log 2>&1
   ```

```bash
#!/usr/bin/env bash
# Nightly backup of the RECO backend: database, uploads, DHL labels, order
# documents, JWT keys, env files and audit logs. Run as root.
# See docs/security/backup-and-restore.md.
set -euo pipefail
umask 077

APP_ROOT="/path/to/backend"        # TODO(owner): backend root on the server
DB_NAME="CHANGE_ME"                # TODO(owner): database name from DATABASE_URL in .env.local
MYSQL_DEFAULTS="/root/.my.cnf"     # credentials of the backup user (mode 600)
BACKUP_DIR="/var/backups/reco"     # local staging area, readable by root only
AGE_RECIPIENT="age1CHANGE_ME"      # TODO(owner): PUBLIC key; the private key must NOT be on this server
KEEP_DAYS=14                       # TODO(owner): how long local copies are kept

stamp="$(date -u +%Y%m%dT%H%M%SZ)"
mkdir -p "$BACKUP_DIR"
work="$(mktemp -d "$BACKUP_DIR/.work-XXXXXX")"     # plaintext, deleted when the script ends
partial="$BACKUP_DIR/.partial-$stamp"              # encrypted, renamed when complete
trap 'rm -rf "$work" "$partial"' EXIT
mkdir -p "$partial"

# 1. Database. --single-transaction: consistent dump without locking the shop.
#    --set-gtid-purged=OFF: without it the dump cannot be imported into another server.
mysqldump --defaults-extra-file="$MYSQL_DEFAULTS" \
  --single-transaction --set-gtid-purged=OFF --no-tablespaces \
  "$DB_NAME" | gzip > "$work/db.sql.gz"
# A complete dump ends with "-- Dump completed"; anything else is a broken backup.
gzip -dc "$work/db.sql.gz" | tail -n 1 | grep -q "Dump completed" \
  || { echo "ERROR: database dump is incomplete" >&2; exit 1; }

# 2. Uploaded files
tar -C "$APP_ROOT" -czf "$work/uploads.tar.gz" public/uploads

# 3. DHL labels and order documents (each folder is created with its first file)
if [ -d "$APP_ROOT/var/storage/dhl-labels" ]; then
  tar -C "$APP_ROOT" -czf "$work/dhl-labels.tar.gz" var/storage/dhl-labels
fi
if [ -d "$APP_ROOT/var/storage/order-documents" ]; then
  tar -C "$APP_ROOT" -czf "$work/order-documents.tar.gz" var/storage/order-documents
fi

# 4. Secrets: JWT keypair and env files
secrets=(config/jwt .env.local)
[ -f "$APP_ROOT/.env.prod.local" ] && secrets+=(.env.prod.local)
[ -f "$APP_ROOT/.env.local.php" ] && secrets+=(.env.local.php)
tar -C "$APP_ROOT" -czf "$work/secrets.tar.gz" "${secrets[@]}"

# 5. Security audit logs
if compgen -G "$APP_ROOT/var/log/audit-*.log" > /dev/null; then
  (cd "$APP_ROOT" && tar -czf "$work/audit-logs.tar.gz" var/log/audit-*.log)
fi

# 6. Which code was running (needed to restore the matching version)
git -C "$APP_ROOT" rev-parse HEAD > "$work/deployed-commit.txt" 2>/dev/null \
  || echo "unknown" > "$work/deployed-commit.txt"

# 7. Encrypt every file, then record checksums of the encrypted files
for f in "$work"/*; do
  age -r "$AGE_RECIPIENT" -o "$partial/$(basename "$f").age" "$f"
done
(cd "$partial" && sha256sum -- *.age > SHA256SUMS)
mv "$partial" "$BACKUP_DIR/$stamp"

# 8. Copy off the server.
# TODO(owner): destination (storage at a different provider or site than the server),
#              the command to copy "$BACKUP_DIR/$stamp" there, and its retention rules.
#              Until this exists, a server loss also destroys every backup.

# 9. Remove old local copies
find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -name '20*' -mtime +"$KEEP_DAYS" -exec rm -rf {} +

echo "$(date -u +%FT%TZ) backup $stamp complete: $(du -sh "$BACKUP_DIR/$stamp" | cut -f1)"
```

After the first run, check by hand: the folder `/var/backups/reco/<timestamp>/` exists,
contains `db.sql.gz.age`, `uploads.tar.gz.age`, `secrets.tar.gz.age`,
`deployed-commit.txt.age` and `SHA256SUMS`, and the log ends with a `backup ... complete` line.
`dhl-labels.tar.gz.age` and `order-documents.tar.gz.age` are there as soon as the first
DHL shipment was booked and the first order confirmation arrived.
Then do a restore test (section 5): a backup that was never restored is not a backup.

`gpg` can be used instead of `age`: replace the line in step 7 with
`gpg --encrypt --recipient <key-id> --output "$partial/$(basename "$f").gpg" "$f"` and
adjust the `*.age` file names.

## 4. Restore procedure

Use this for a full loss (new server) or a partial one (only the database, only the
uploads; then do only the matching steps). Write down the time of every step.

**Before you start**

- [ ] If this follows a security incident: preserve evidence first (`incident-response.md`, section 4.2) and do not restore onto a server that may still be compromised.
- [ ] Decide which backup to restore: the newest one from **before** the damage.
- [ ] If the old database still exists, dump it before overwriting it, even when it is damaged.
- [ ] Stop the services that write data: `sudo systemctl stop reco-messenger php8.3-fpm`.
- [ ] Pause the two abas cron lines (`app:erp:send-pending` and `app:erp:fetch-confirmations`, see `README.md`): comment them out with `crontab -e` for the user they run as. Otherwise the next run, at most 15 minutes after the import, sends restored orders to abas again as real orders (`incident-response.md`, section 4.3, says the same). They go back in at the end of step 6, after the checks of step 4.
- [ ] On a new server, check the prerequisites first (list below).

**Prerequisites of a new server**

- [ ] PHP 8.3 with PHP-FPM and Composer, and the extensions CI installs (`PHP_EXTENSIONS` in `.github/workflows/ci.yml`; check with `php -m`).
- [ ] MySQL 8.0 (the version the code and CI are built for).
- [ ] nginx with TLS certificates for the API, webshop and admin host names.
- [ ] `wkhtmltopdf` (order PDFs), `age` (backups), `git`.
- [ ] Node 24 (`.nvmrc` of the two frontends) for the webshop's server-side rendering (`reco-ssr`) and to build the two frontends.
- [ ] The repositories to check out (backend, admin app, webshop) and the access to clone them.
- TODO(owner): where the systemd units (`reco-messenger`, `reco-ssr`) and the nginx configuration are kept, so they can be recreated.

**Step 1: Get and decrypt the backup** (the private key is needed)

```bash
mkdir -p /root/restore && cd /root/restore
# copy the chosen backup folder here, then:
sha256sum -c SHA256SUMS
for f in *.age; do age -d -i /path/to/reco-backup.key -o "${f%.age}" "$f"; done
cat deployed-commit.txt
```

Remove the private key from the server again when the restore is finished.

**Step 2: Code** (skip if the application is still installed and intact)

Check out the backend at the commit from `deployed-commit.txt`, so the code matches the
database, then install the dependencies. `APP_ENV=prod` matters: before step 3 restores
`.env.local`, the committed `.env` says `dev`, and composer's `cache:clear` would then boot
the dev kernel, whose bundles `--no-dev` does not install, and stop with an error.

Run every console command of this procedure as the user PHP-FPM runs as (see step 5),
for example `sudo -u www-data php bin/console ...`, not as root: commands run as root
leave `var/cache` owned by root and PHP-FPM cannot write it.

```bash
cd <backend-root>
git checkout <commit from deployed-commit.txt>
APP_ENV=prod composer install --no-dev --optimize-autoloader
```

- TODO(owner): the normal deployment procedure for the three applications (the deploy scripts are not in the repositories): link or describe it here, including how the admin app and webshop are built and how `reco-ssr` is started.

**Step 3: Secrets**

```bash
tar -C <backend-root> -xzf /root/restore/secrets.tar.gz     # config/jwt/*.pem, .env.local, .env.prod.local
```

On a new server, check `DATABASE_URL`, `CLIENT_APP_URL`, `ADMIN_APP_URL`, `DEFAULT_URI`
and `ERP_MIDDLEWARE_URL` in `.env.local` (see `.env.local.dist`) and `CORS_ALLOW_ORIGIN`
in `.env.prod.local`. If `.env.local.php` exists, Symfony reads only that file: delete
it, or regenerate it with `composer dump-env prod` after editing `.env.local`. If the
host names change, the two frontends must be rebuilt with the new API address
(`apiBaseUrl` in `src/environments/environment.prod.ts` and `environment.staging.ts` of
the admin app and the webshop), and the webshop's SSR process needs the new `APP_ORIGIN`
and `API_ORIGIN`. If the address of the API changes, the operator of the ERP middleware
must point its callbacks (`/webhook/...`) at the new address: the order message does not
carry a callback address. If the backup
follows a security incident, do **not** reuse the old secrets: create new ones
(`incident-response.md`, section 4.3 D).

If the JWT keys are missing or must not be reused: set `JWT_PASSPHRASE` in `.env.local`
and run `php bin/console lexik:jwt:generate-keypair --overwrite` (without `--overwrite`
it stops when the restored keys are there). All users then log in again.

**Step 4: Database**

```bash
mysql -e "CREATE DATABASE IF NOT EXISTS <db-name> CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
gunzip -c /root/restore/db.sql.gz | mysql <db-name>
# On a new server: the application user of DATABASE_URL and the backup user (section 3)
mysql -e "CREATE USER IF NOT EXISTS '<app-user>'@'localhost' IDENTIFIED BY '<password from DATABASE_URL>'"
mysql -e "GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, LOCK TABLES ON <db-name>.* TO '<app-user>'@'localhost'"
mysql -e "CREATE USER IF NOT EXISTS 'reco_backup'@'localhost' IDENTIFIED BY '<password from /root/.my.cnf>'"
mysql -e "GRANT SELECT, SHOW VIEW, TRIGGER, LOCK TABLES ON <db-name>.* TO 'reco_backup'@'localhost'"
```

Do **not** run `doctrine:migrations:migrate` or `doctrine:schema:update` to "repair" the
schema: the dump already contains the complete schema and the list of applied migrations.

Messages that were waiting to be sent when the backup was taken are in the dump and would
be sent again when the worker starts (duplicate order e-mails, and abas handoffs). Look at
them first. Drop the waiting abas handoffs unless each was checked against abas; drop the
rest too unless they are known to be still needed:

```bash
cd <backend-root>
php bin/console messenger:stats
# Default: drop the waiting abas handoffs (SendOrderToErpMessage)
php bin/console dbal:run-sql "DELETE FROM messenger_messages WHERE queue_name = 'default' AND body LIKE '%SendOrderToErpMessage%'"
# To drop every waiting message instead of sending it:
php bin/console dbal:run-sql "DELETE FROM messenger_messages WHERE queue_name = 'default'"
```

The handoff of orders to the ERP needs the same care when `ERP_SEND_MODE=on`, because
there is no abas test system. Check two things before the worker is started and before
the `app:erp:send-pending` cron job runs again:

- An order that was handed to abas after the backup was taken is shown as not yet sent
  by the restored database and would be sent a second time. List what would be sent
  (this command sends nothing):

  ```bash
  php bin/console app:erp:send-pending --dry-run
  ```
- The counter for order numbers (table `order_number_sequence`) is back at its value
  from the backup. Numbers given to orders placed after the backup would be given out
  again, and abas may already hold orders with those numbers. Move the counter past the
  highest order number abas has received:

  ```bash
  php bin/console dbal:run-sql "INSERT INTO order_number_sequence (id) VALUES (<highest order number abas has received>)"
  ```
- TODO(owner): who at Starlinger confirms which orders abas already has, and how an order that must not be sent again is handled.

**Step 5: Files**

```bash
tar -C <backend-root> -xzf /root/restore/uploads.tar.gz        # public/uploads/
[ -f /root/restore/dhl-labels.tar.gz ] && tar -C <backend-root> -xzf /root/restore/dhl-labels.tar.gz            # var/storage/dhl-labels/
[ -f /root/restore/order-documents.tar.gz ] && tar -C <backend-root> -xzf /root/restore/order-documents.tar.gz  # var/storage/order-documents/
[ -f /root/restore/audit-logs.tar.gz ] && tar -C <backend-root> -xzf /root/restore/audit-logs.tar.gz
```

Make sure the user PHP-FPM runs as can read and write `public/uploads/`, `var/`
(including `var/storage/`) and `config/jwt/`.

- TODO(owner): the user and group PHP-FPM runs as on this server (Ubuntu default: `www-data`), for the `chown` after a restore.

**Step 6: Start the application**

```bash
cd <backend-root>
php bin/console cache:clear
sudo systemctl restart php8.3-fpm
sudo systemctl restart reco-messenger      # worker + scheduler
sudo systemctl restart reco-ssr            # webshop server-side rendering
sudo systemctl reload nginx
```

Only now, after the checks of step 4, put the two abas cron lines back (`crontab -e`).

**Step 7: Verify**

- [ ] `curl -s https://<api-host>/health` returns `"status":"ok"` (see `incident-response.md`, section 2.2, for "degraded").
- [ ] `systemctl status reco-messenger reco-ssr php8.3-fpm nginx`: all active.
- [ ] Log in to the admin app. Open a user list and an order.
- [ ] Log in to the webshop as a customer. Open a product with an image (checks `public/uploads/`), put it in the cart.
- [ ] Open the newest order in the admin app and compare it with what the customer expects: this shows how much data was lost between the backup and the failure.
- [ ] Trigger a password-reset e-mail for a test account and check that it arrives (checks the worker and SMTP).
- [ ] `php bin/console messenger:failed:show`: no new failed messages.
- [ ] A new line appears in `var/log/audit-<today>.log` for your login.

**Step 8: Afterwards**

- [ ] Tell the customer IT contact what was restored, from which backup, and which period of data is missing.
- [ ] Orders and changes made after the backup are lost: agree with the customer how they are re-entered.
- [ ] Delete `/root/restore` (it holds unencrypted data and secrets).
- [ ] On a new server: recreate the backup job (section 3: `/root/.my.cnf`, the script, `/etc/cron.d/reco-backup`, the public key in `AGE_RECIPIENT`).
- [ ] Run the backup script once and confirm it completes.
- [ ] Record the restore in the table in section 5.

## 5. Quarterly restore test

Restore the newest off-server backup onto a **separate** machine (a temporary server or a
local virtual machine, never the production server). The test proves the backup, the
private key and this document all work.

- TODO(owner): who runs the test, and on which machine.

Checklist:

- [ ] Take the newest backup from the **off-server** storage, not from the server's local copies.
- [ ] `sha256sum -c SHA256SUMS` passes.
- [ ] Decrypt with the private key taken from where it is normally stored.
- [ ] Import the database into an empty MySQL 8.0. No errors.
- [ ] Compare with production: run the three queries below on both. The counts must be close, and the newest order must be from the day of the backup.

  ```sql
  SELECT COUNT(*) FROM user;
  SELECT COUNT(*) FROM `order`;
  SELECT MAX(created_at) FROM `order`;
  ```
- [ ] Unpack `uploads.tar.gz`; open three images, one of them uploaded recently.
- [ ] Unpack `secrets.tar.gz`; `config/jwt/private.pem`, `config/jwt/public.pem`, `.env.local` and `.env.prod.local` are there.
- [ ] If possible, start the backend against the restored database and check `/health` and a login. In the test copy, first make it harmless, so no e-mail reaches real customers, no order reaches abas and nothing is booked at DHL:
  - delete `.env.local.php` if the archive contained it (Symfony would read only that file);
  - write `MAILER_DSN=null://null`, `ERP_SEND_MODE=off` and empty `DHL_EXPRESS_*` login values into `.env.prod.local`, which wins over `.env.local`; make sure no unit or pool sets them as real environment variables;
  - check before the first login: `php bin/console app:erp:send-pending --dry-run` prints `ERP_SEND_MODE: off` and sends nothing;
  - do **not** start the worker or any cron job.
- [ ] Measure the time from "start" to "login works"; compare it with the RTO.
- [ ] Destroy the test machine and every decrypted file.
- [ ] Record the result below. If anything failed: fix it and repeat the test within two weeks.

| Date | Tester | Backup tested (timestamp) | Source (off-server location) | Database imported (yes/no) | Row counts match (yes/no) | Uploads readable (yes/no) | Login worked (yes/no/not tested) | Time needed | Problems found and follow-up |
|------|--------|---------------------------|------------------------------|----------------------------|---------------------------|---------------------------|----------------------------------|-------------|------------------------------|
| | | | | | | | | | |
| | | | | | | | | | |
| | | | | | | | | | |
| | | | | | | | | | |
