# Incident response: RECO webshop

> **Status: Draft, not yet approved by <owner>.** Written for the development agency and
> the customer's IT contact. Every `TODO(owner):` line must be filled in before this
> document is adopted.

Covers the three RECO applications (API, admin app, webshop), which run on one Ubuntu
server: nginx, PHP-FPM 8.3, MySQL 8.4, the SSR service `reco-ssr` and the Messenger worker
`reco-messenger` (which also runs the scheduler).

Commands are run on the server, in the backend root (shown as `<backend-root>`).

- TODO(owner): absolute path of `<backend-root>` on the server.
- TODO(owner): the Linux user that owns the application files and runs deploys.
- TODO(owner): confirm the systemd unit names used below. `reco-ssr` and `reco-messenger`
  are this project's units; `nginx`, `php8.3-fpm` and `mysql` are the Ubuntu package defaults.

## 1. Roles

| Role | What this person does | Name | Phone | E-mail |
|------|-----------------------|------|-------|--------|
| Incident lead | Decides severity, containment and when the incident is closed. Keeps the incident log. | TODO(owner) | TODO(owner) | TODO(owner) |
| Technical responder (agency) | Works on the server: contains, collects evidence, fixes, restores. | TODO(owner) | TODO(owner) | TODO(owner) |
| Customer IT contact | Approves taking the system offline. Link to the customer's management. | TODO(owner) | TODO(owner) | TODO(owner) |
| Reporting contact | Sends notifications to the authority / CSIRT and the data protection authority. | TODO(owner) | TODO(owner) | TODO(owner) |
| Customer communication | Writes and sends messages to webshop customers. | TODO(owner) | TODO(owner) | TODO(owner) |
| Deputy for each role | Takes over on holidays and sick leave. | TODO(owner) | TODO(owner) | TODO(owner) |

- TODO(owner): hosting provider support contact (phone, e-mail, customer number).
- TODO(owner): who may be called outside office hours, and on which number.

## 2. How an incident is detected here

### 2.1 Security audit log

File: `<backend-root>/var/log/audit-YYYY-MM-DD.log`, one JSON object per line, one file per
day, 90 daily files kept (`config/packages/monolog.yaml`).

Each record written by `src/Service/AuditLogger.php` has `message` (the event name) and a
`context` object with `event`, `actor` (`{id, email}` or `"anonymous"`), `target_user_id`,
`ip`, `timestamp`, plus event-specific fields. The file also contains a few plain log lines
from the login code; filter on the event name to skip them.

| Event | Meaning | Worth an alert when |
|-------|---------|---------------------|
| `login.failure` (`identifier`, `reason`) | Wrong password or unknown account | Many per hour, many accounts from one IP, or one account from many IPs |
| `account.locked` (`target_email`, `failed_attempts`, `locked_until`) | Account locked after repeated failures | Every occurrence |
| `rate_limit.exceeded` (`limiter`, `identifier`) | A rate limit was hit (login, API, sensitive operations) | Repeated, or on the `api` limiter for a logged-in user (scraping) |
| `token.refresh.failure` (`reason`) | A refresh token was rejected or missing | A burst can mean stolen or replayed tokens |
| `password.reset.requested` / `password.reset.completed` | Password reset flow | Bursts of requests; a completed reset the user did not ask for |
| `password.changed` | A password was changed | Reported by the user as not theirs |
| `user.created`, `user.deleted` | Account created / deleted | Actor or time is unexpected |
| `user.roles_changed` (`new_roles` and others) | Roles changed | Every change that grants `ROLE_ADMIN`, `ROLE_CLIENT_ADMIN`, `ROLE_USER_CLIENT_AGENT` or `ROLE_FINANCE` |
| `user.active_changed` (`old_is_active`, `new_is_active`) | Account activated / deactivated | A deactivated account is switched back on |
| `user.client_changed` (`old_client_id`, `new_client_id`) | Account moved to another company | Every occurrence: the account takes its order history along |
| `user.email_changed`, `user.username_changed` (old and new value) | Login identifier changed | Followed by a password reset for the new address |
| `client.created`, `client.deleted`, `client.changed` (`fields`, `values`) | Company record created, deleted or changed | `isClientAgent` switched on, `isActive`/`isArchived` switched back, purchase limit raised |
| `client.managed_clients_changed` (`added_client_ids`, `removed_client_ids`) | Companies an agent company may order for | Every added link |
| `invitation.created`, `invitation.accepted` | User invitations | Invitations nobody recognises |
| `data.export` (`export`, `path`) | Excel/PDF export of users, clients, orders or products | Many exports in a short time, or by an unexpected account |
| `login.success`, `token.refresh.success`, `logout` | Normal activity | Login from an unexpected IP for an admin account |

Useful commands (need `jq`):

```bash
cd <backend-root>/var/log

# Everything one account did or had done to it today
jq -c --arg e "user@example.com" 'select((.context.actor | type == "object" and .email == $e) or .context.target_email == $e)' audit-$(date +%F).log

# Failed logins per IP, last 7 days
cat $(ls audit-*.log | tail -7) | jq -r 'select(.message == "login.failure") | .context.ip' | sort | uniq -c | sort -rn | head

# All privilege changes and exports
cat audit-*.log | jq -c 'select(.message == "user.roles_changed" or .message == "user.client_changed" or .message == "client.managed_clients_changed" or .message == "data.export")'
```

- TODO(owner): who reviews the audit log, and how often (proposal: weekly, plus the alerts above).
- TODO(owner): which tool sends the alerts (none is set up in the repositories).

### 2.2 Health endpoint

`GET https://<api-host>/health` (public, `src/Controller/HealthController.php`):

- `200 {"status":"ok","db":true,"failedMessages":0,"erpAttention":0,"oldestWaitingMessageSeconds":null}`:
  everything fine.
- `200` with `"status":"degraded"`: up, but something waits for a person:
  - `failedMessages` above 0: messages (mostly e-mails) that failed after about three
    hours of retries (`php bin/console messenger:failed:show`);
  - `erpAttention` above 0: placed orders that did not reach abas (the admin's
    "Not in abas" tab);
  - `oldestWaitingMessageSeconds` above 300: due messages are not being handled, the
    worker (`reco-messenger`) is not running. Mails, abas handoffs and tracking stop.
- `503 {"status":"error","db":false,...}`: database not reachable.

- TODO(owner): uptime monitor (proposal: every minute; alert on anything but `200` with
  `"status":"ok"`), on three addresses: the API's `/health`, the webshop's start page
  and the admin's start page (the webshop's Node process and the admin host are not
  seen by `/health`).

### 2.3 Failed messages and services

```bash
cd <backend-root>
php bin/console messenger:failed:show        # list failed e-mails / notifications
php bin/console messenger:stats              # messages waiting in "async" and "failed"
systemctl status reco-messenger reco-ssr nginx php8.3-fpm mysql
```

### 2.4 Reports from people

Customers, the customer's staff or the agency notice something (cannot log in, strange
orders, e-mails they did not expect, a changed price). Vulnerability reports arrive at the
address in `SECURITY.md`.

Whoever receives a report tells the incident lead immediately and writes down: who
reported, when, what exactly they saw, and any screenshots.

## 3. Severity

The incident lead sets the level. When unsure, choose the higher one.

| Level | Meaning | Examples for this system | Start working | Reporting check (sections 5 and 6) |
|-------|---------|--------------------------|---------------|------------------------------------|
| **S1 Critical** | Data exposed or changed by an attacker, or the shop is down and cannot be brought back quickly | Database or backup copied by an outsider; admin account taken over; JWT private key or `.env.local` leaked; server compromised; ransomware; database lost | Immediately, any hour | Yes, at once |
| **S2 High** | A real weakness or a contained attack; no confirmed data loss | One customer account taken over; a user could see another company's orders or prices; credential-stuffing wave with lockouts; a secret committed to git; shop down for more than TODO(owner) hours | Within 1 hour in office hours, TODO(owner) otherwise | Yes, within 4 hours |
| **S3 Medium** | Limited effect, no personal data involved | E-mails not sent (worker stopped: `oldestWaitingMessageSeconds` rising; relay down: `failedMessages` rising); DHL tracking not updating; a dependency advisory that is exploitable in our setup | Same working day | Only if it gets worse |
| **S4 Low** | No effect yet | Port scans, isolated failed logins, an advisory that does not apply to our setup | Next planned work | No |

## 4. First hour checklist

Work top to bottom. Write the time next to every step in the incident log (section 9).

### 4.1 Start

- [ ] Name the incident lead. Start the incident log.
- [ ] Write down the time **you became aware**: the reporting deadlines in sections 5 and 6 run from this moment.
- [ ] Set the severity (section 3).
- [ ] Use phone or a channel that does not depend on the affected system.

### 4.2 Preserve evidence before changing or restarting anything

Copy to a new folder outside the web root, then off the server:

```bash
EVID=/root/incident-$(date -u +%Y%m%dT%H%MZ) && mkdir -p "$EVID" && cd "$EVID"

cp -a <backend-root>/var/log/audit-*.log .            # security audit trail (90 days)
cp -a <backend-root>/var/log/prod-*.log .             # application errors (90 days)
cp -a <backend-root>/var/log/*.log . 2>/dev/null      # any other application log files
journalctl -u reco-messenger --since "-14 days" > reco-messenger.journal.txt
journalctl -u reco-ssr       --since "-14 days" > reco-ssr.journal.txt
journalctl -u php8.3-fpm     --since "-14 days" > php-fpm.journal.txt
cp -a /var/log/nginx .                                 # web access and error logs
cp -a /var/log/auth.log* .                             # SSH logins
cp -a /var/log/mysql . 2>/dev/null                     # MySQL error log
cp -a /var/log/php8.3-fpm.log* . 2>/dev/null           # PHP-FPM error log
last -Faiw > last-logins.txt; who -a > who.txt; ps auxf > processes.txt; ss -tulpn > listening-ports.txt
git -C <backend-root> rev-parse HEAD > deployed-commit.txt
git -C <backend-root> status --short > changed-files-on-server.txt
sha256sum * > SHA256SUMS 2>/dev/null
```

- In production every error is written, together with the records of the same request or
  message before it (up to 50), to `var/log/prod-YYYY-MM-DD.log` (JSON lines, 90 days)
  and to stderr (`config/packages/monolog.yaml`). Warnings and notices without a later
  error are not kept. The stderr copy reaches the PHP-FPM log only if the pool has
  `catch_workers_output = yes` (off by default, and long lines are cut at `log_limit`);
  for the worker it is in the `reco-messenger` journal, for cron jobs in the cron mail.
  TODO(owner): check the pool with `php-fpm8.3 -tt 2>&1 | grep -E 'catch_workers_output|error_log'`.
- The log paths under `/var/log/` are the Ubuntu defaults.
  TODO(owner): confirm them for this server.
- [ ] If data may have been changed or stolen: take a database dump now and keep it with the evidence (see `backup-and-restore.md`, section 3). Do not overwrite the last good backup.
- [ ] Do not delete anything, do not "clean up", do not reinstall yet.
- TODO(owner): where evidence is stored off the server, and who may access it.

### 4.3 Contain: pick what fits

**A. Deactivate one account** (account taken over, or a user who must lose access)

In the admin app: Users, the row's menu, **Deactivate** (or the **Active** switch in the
user's form). This writes `user.active_changed` to the audit log and deletes the user's
refresh tokens, so the next token refresh fails.

If the admin app cannot be used (for example the admin account itself was taken over),
do it on the server:

```bash
cd <backend-root>
php bin/console dbal:run-sql "UPDATE user SET is_active = 0 WHERE email = 'user@example.com'"
php bin/console dbal:run-sql "DELETE FROM refresh_tokens WHERE username = 'user@example.com'"
```

The direct SQL change is **not** written to the audit log; note it in the incident log.

An inactive account is rejected at login, on every API call and on token refresh
(`App\Security\UserChecker` in `config/packages/security.yaml`), so this works at once.
The same holds for every user of a company that is switched off (Customers or Agents,
the company's **Is active** switch off; an archived company counts as off too),
administrators excepted: use that when a whole customer account must lose access. Their
refresh tokens are not deleted by this, but every refresh is refused.

**B. Log everyone out** (stolen tokens, leaked JWT key, admin takeover, unsure how far it went)

Access tokens are valid for 15 minutes and refresh tokens for 30 days. Both steps are needed:
new keys make every existing access token invalid; deleting the refresh tokens stops
browsers from silently getting a new one.

```bash
cd <backend-root>

# 1. New passphrase: generate one and put it in .env.local as JWT_PASSPHRASE=...
php -r 'echo bin2hex(random_bytes(24)), PHP_EOL;'

# 2. New keypair (overwrites config/jwt/private.pem and public.pem)
php bin/console lexik:jwt:generate-keypair --overwrite

# 3. Remove all refresh tokens
php bin/console dbal:run-sql "DELETE FROM refresh_tokens"

# 4. Apply
php bin/console cache:clear
sudo systemctl restart php8.3-fpm reco-messenger
```

- If `<backend-root>/.env.local.php` exists, the passphrase is read from that file: rebuild
  it with `composer dump-env prod` after editing `.env.local`.
- Check: an old browser session is sent to the login page; a fresh login works.
- All users must log in again. Passwords are **not** changed by this. If passwords may
  be known to the attacker, also deactivate or reset the affected accounts.

**C. Take the API offline** (attack in progress, data leaking, need time)

```bash
sudo systemctl stop php8.3-fpm        # API answers 502; the admin app and webshop load but cannot log in or show data
sudo systemctl stop reco-messenger    # no more e-mails, no orders handed to the ERP, no DHL tracking refresh, no scheduled jobs
```

If the ERP commands are scheduled in cron (`app:erp:send-pending`,
`app:erp:fetch-confirmations`), they do not depend on these services: disable those cron
lines as well. While PHP-FPM is stopped the callbacks of the ERP middleware fail too.

To take all three applications offline: `sudo systemctl stop nginx`.
Back online: `sudo systemctl start php8.3-fpm reco-messenger nginx`, then check `/health`.

- TODO(owner): a maintenance page in nginx, so customers see a message instead of an error.
- TODO(owner): who may decide to take the shop offline (proposal: incident lead together with the customer IT contact; the technical responder alone for S1 when nobody can be reached within 15 minutes).

**D. A secret was exposed** (in git, in a log, in a ticket, in a leaked backup)

| Secret | Where it lives | Rotate by |
|--------|----------------|-----------|
| JWT keypair + `JWT_PASSPHRASE` | `config/jwt/*.pem`, `.env.local` | Procedure B |
| `APP_SECRET` | `.env.local` | New value (`php -r 'echo bin2hex(random_bytes(24));'`), `cache:clear`, restart PHP-FPM and the worker |
| Database password | `DATABASE_URL` in `.env.local`, MySQL user | Change it in MySQL and in `.env.local`, `cache:clear`, restart PHP-FPM and the worker |
| SMTP password | `MAILER_DSN` in `.env.local` | Change it at the mail provider, then in `.env.local` |
| DHL Express credentials (booking and tracking) | `DHL_EXPRESS_USERNAME`, `DHL_EXPRESS_PASSWORD`, `DHL_EXPRESS_ACCOUNT_NUMBER` in `.env.local` | Request new ones from DHL, then update `.env.local`. Check with `php bin/console app:dhl:check` |
| ERP webhook token | `ERP_WEBHOOK_TOKEN` in `.env.local`, and the same value in Starlinger's ERP middleware | Agree a new value with the operator of the middleware, then set it in `.env.local`. Until both sides use the same value the callbacks under `/webhook/` are answered with 401 |
| SSH keys, server passwords | Server, hosting control panel | TODO(owner): procedure with the hosting provider |
| User passwords (hashes leaked) | `user` table | Force resets for affected accounts, then procedure B |

If the secret is in git history, removing the file is not enough: rotate it first, then
purge it from the history of every copy of the repository.

**E. Server itself compromised**: stop here and call the hosting provider. Do not keep
using the server. Plan a rebuild on a clean server from backups (`backup-and-restore.md`)
and rotate **every** secret in the table above.

### 4.4 Before the hour is over

- [ ] Is the attack stopped, or only slowed down? Write down what is still open.
- [ ] Does section 5 or 6 apply? Tell the reporting contact now, not later.
- [ ] Agree the time of the next update (proposal: every 2 hours for S1, twice a day for S2).

## 5. NIS 2 reporting (Directive (EU) 2022/2555, Article 23)

**Whether this applies must be confirmed by the owner.** The deadlines below bind
"essential" and "important" entities. Whether the owner is one, and whether the webshop is
part of the services in scope, is a legal question this document cannot answer.

- TODO(owner): is the owner in scope of NIS 2 (essential or important entity)? Yes / No / under review.
- TODO(owner): competent authority or CSIRT for the owner's member state, and how to reach it (portal, e-mail, phone).
- TODO(owner): the national law that implements NIS 2 may set extra rules or forms; name it here.
- TODO(owner): if the agency is only a supplier, the contract deadline for the agency to inform the owner (proposal: within 4 hours of becoming aware).

An incident is **significant** (Article 23(3)) if it has caused or can cause severe
operational disruption of the services or financial loss for the entity, **or** has
affected or can affect other people or organisations by causing considerable material or
non-material damage. S1 incidents normally qualify; S2 incidents must be checked.

Checklist. The clock starts when the entity **becomes aware** of the significant incident:

| Deadline | What | Done (date, time, by) |
|----------|------|-----------------------|
| Within **24 hours** | **Early warning** to the CSIRT / competent authority: that there is a significant incident, whether it is suspected to be caused by unlawful or malicious acts, whether it could have cross-border impact | |
| Within **72 hours** | **Incident notification**: update of the early warning, first assessment of severity and impact, indicators of compromise where available | |
| On request | **Intermediate report**: status updates asked for by the CSIRT / authority | |
| Within **one month** of the incident notification | **Final report**: detailed description, severity and impact, type of threat or root cause, mitigation applied and ongoing, cross-border impact if any. If the incident is still ongoing: a progress report now, the final report within one month after it is handled | |
| Without undue delay | Inform the recipients of the service who may be affected, where appropriate (see section 7) | |

Send the early warning even when little is known. It can say "under investigation".

## 6. GDPR personal data breach (runs in parallel)

The system holds personal data: user accounts (name, e-mail, phone), company contacts,
delivery addresses, orders and support tickets. If such data was disclosed, lost, changed
or made unavailable, this is a personal data breach **in addition to** section 5.

| Deadline | What | Done (date, time, by) |
|----------|------|-----------------------|
| Without undue delay | If the agency or the hosting provider found the breach: inform the owner (the controller) (GDPR Article 33(2)) | |
| Within **72 hours** of becoming aware | The controller notifies the data protection authority, unless the breach is unlikely to result in a risk to people. If later than 72 hours, give the reasons for the delay (Article 33(1)) | |
| Without undue delay | If the risk to the people concerned is high: inform them directly, in plain language (Article 34) | |
| Always | Record the breach, its effects and what was done, even when it is not notified (Article 33(5)). The incident log and the review in section 8 serve as this record | |

- TODO(owner): the competent data protection authority and its breach notification form.
- TODO(owner): the owner's data protection officer or privacy contact.
- TODO(owner): who is the controller and who is a processor for the webshop data (owner, agency, hosting provider), and where the data processing agreements are kept.

## 7. Customer communication

- Only the person in the "Customer communication" role sends messages. One version of the
  facts, agreed with the incident lead.
- Say what happened, what data is affected, what we did, what the customer should do
  (for example: set a new password), and whom to contact. No guesses, no blame.
- Do not send links that ask for a password. Tell people to open the webshop as usual.
- If accounts were logged out (procedure B), tell customers that a new login is expected.
- Do not use the webshop's own mail sending if the server may be compromised.

- TODO(owner): who approves the text before it is sent.
- TODO(owner): how the customer list is obtained when the system is offline.
- TODO(owner): where status updates are published while the shop is down.

## 8. Post-incident review

Hold within 10 working days after closing an S1 or S2 incident. Fill in and file with the
incident log.

```text
Incident ID:
Review date / participants:

1. Summary (three sentences: what happened, effect, how it ended)
2. Timeline (first sign, became aware, contained, fixed, closed)
3. How was it detected? Could it have been detected earlier (which audit event, which alert)?
4. Root cause
5. What data and which customers were affected? How do we know?
6. What worked in the response? What slowed us down?
7. Notifications sent (NIS 2, GDPR, customers): to whom, when, within the deadline?
8. Secrets rotated (JWT keys, APP_SECRET, database, SMTP, DHL, ERP webhook token, SSH): which, when
9. Actions to prevent a repeat, each with an owner and a due date
10. Changes needed in this document, in backup-and-restore.md or in suppliers.md
```

## 9. Incident log

One table per incident. Add a row for every observation, decision and action, as it happens.

```text
Incident ID:            (year-number, e.g. 2026-001)
Became aware (date, time, time zone):
Reported by:
Incident lead:
Severity (S1 to S4) and who set it:
NIS 2 significant? (yes / no / checking), decided by, at:
Personal data affected? (yes / no / checking), decided by, at:
Closed (date, time, by):
```

| Date and time (UTC) | Who | What was observed, decided or done | Evidence (file, log line, screenshot) |
|---------------------|-----|-------------------------------------|----------------------------------------|
| | | | |
| | | | |
| | | | |
