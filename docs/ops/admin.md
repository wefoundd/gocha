# Web admin (3-16): runbook

The staff admin lives at `https://app.gocha.ai/admin`, served by the same Laravel app as
the API. Design: `docs/design/admin.md`. Nothing here has been run on the server yet.

## 1. What the server needs

| # | Step | Why |
|---|---|---|
| 1 | Deploy the code (`scripts/deploy-to-contabo.sh`). It runs the migration that adds `admin_accounts` and `admin_audit_log` | Tables |
| 2 | Add the nginx rule below, `nginx -t`, reload | Without it `/admin` shows the app shell instead of the admin |
| 3 | Check the audit triggers (section 4) | The database-level append-only guard |
| 4 | Create the first admin (section 3) | Nobody can sign in until then |
| 5 | Run the checks (section 5) | |

No new packages, no new secrets, no queue or cron change, no new PHP extension.
Order does not matter for safety: before step 2 the admin is simply unreachable, and
before step 4 nobody has a sign-in.

## 2. nginx rule

`location /` on `app.gocha.ai` falls back to the SPA's `index.html`, so `/admin` needs its
own block. It is already in `deploy/nginx/app.gocha.ai.conf.template` and in the staging
vhost that `scripts/server/provision-staging.sh` writes. On the server, add it by hand to
`/etc/nginx/sites-available/app.gocha.ai` (and the staging vhost), next to the `/api` and
`/sanctum` blocks:

```nginx
    # Web admin: server-rendered by Laravel, not the SPA. Only /admin and /admin/...
    location = /admin {
        try_files $uri /index.php?$query_string;
    }

    location ^~ /admin/ {
        # `^~` skips the server's regex blocks, so the dotfile deny is repeated here.
        location ~ /\. {
            deny all;
        }
        try_files $uri $uri/ /index.php?$query_string;
    }
```

```bash
cp /etc/nginx/sites-available/app.gocha.ai /root/app.gocha.ai.before-admin   # backup
# edit the file, then:
nginx -t && systemctl reload nginx
```

- `location = /admin` plus `location ^~ /admin/` match only `/admin` and `/admin/...`, not
  `/administrator` or `/admin.php`. Rydit's vhosts are not touched.
- The admin has no CSS, JS or image files (styles are inline), so no asset rule is needed
  and nothing is copied into `public/`.
- The web app has no `/admin` screen, so no app route is hidden by this.
- Roll back: restore the backup, `nginx -t`, reload. `/admin` then shows the app shell again.

Optional hardening, owner's choice: limit `/admin` to office or VPN addresses by adding
`allow <address>; deny all;` lines inside both blocks.

## 3. First admin and day-to-day commands

Run on the server in `/var/www/html/gocha` as `www-data` (`sudo -u www-data php artisan ...`).

```bash
# The person needs a Gocha user with this email first (sign in to the app once,
# or: php artisan gocha:provision-user owner@example.com).
php artisan gocha:admin-create owner@example.com                 # role admin; asks for the password twice
php artisan gocha:admin-create helper@example.com --role=support

php artisan gocha:admin-reset-2fa owner@example.com     # lost phone
php artisan gocha:admin-disable helper@example.com      # off, signs them out now
php artisan gocha:admin-disable helper@example.com --enable
```

- The password is typed at a hidden prompt. Never put it on the command line. 12
  characters or more. Use a password manager.
- At the first sign-in at `/admin/login` the person adds the key to an authenticator app
  and gets 8 recovery codes, shown once.
- `gocha:admin-create` on an existing sign-in sets a new password and role (after a
  confirmation) and signs out its sessions.
- `gocha:admin {email}` still only sets the API flag for the in-app admin review screen.
  `gocha:admin {email} --revoke` also turns off that person's web admin sign-in.
- Before `gocha:admin-reset-2fa`, confirm the person's identity by a second channel
  (a call). After it, their password alone can set up a new authenticator, so also reset
  the password if it may be known.
- An account locks for 15 minutes after 5 wrong passwords or codes. To unlock at once,
  run `gocha:admin-create` for it (new password) or wait.

## 4. Audit log guard

The migration creates two triggers that make the database refuse `UPDATE` and `DELETE` on
`admin_audit_log`. If the database user may not create triggers (MySQL/MariaDB with
binary logging and no `SUPER`/`log_bin_trust_function_creators`), the migration still
succeeds and writes a warning to `storage/logs/laravel.log`.

Check:

```bash
mysql -e "SELECT trigger_name FROM information_schema.triggers WHERE event_object_table='admin_audit_log';" 
# expected: admin_audit_log_no_update and admin_audit_log_no_delete
```

The audit page (`/admin/audit`) also says whether the database guard is on.

If they are missing, create them once as a database admin user (replace the database name):

```sql
USE gocha_db_name;
CREATE TRIGGER admin_audit_log_no_update BEFORE UPDATE ON admin_audit_log
  FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'admin_audit_log is append-only';
CREATE TRIGGER admin_audit_log_no_delete BEFORE DELETE ON admin_audit_log
  FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'admin_audit_log is append-only';
```

Proven on SQLite (tests), a local MySQL 9.6 and MariaDB 10.11 in CI (as root). Not yet
with the server's database user.

`staging-refresh-db.sh` copies production data into staging: the audit log and the admin
sign-ins (password hashes, encrypted authenticator keys) go with it. Staging has a
different `APP_KEY`, so copied authenticator keys cannot be read there; create staging
admins with `gocha:admin-create` and reset their 2FA.

## 5. Checks after the nginx rule

```bash
curl -sI https://app.gocha.ai/admin | head -5
# 302, Location: https://app.gocha.ai/admin/login

curl -sI https://app.gocha.ai/admin/login | grep -iE 'HTTP/|set-cookie|content-security|x-frame|cache-control'
# 200
# set-cookie: gocha_admin_session=...; path=/admin; secure; httponly; samesite=strict
# no XSRF-TOKEN cookie and no app session cookie
# content-security-policy: default-src 'none'; ...   x-frame-options: DENY   cache-control: no-store, private

curl -s -o /dev/null -w '%{http_code}\n' -X POST https://app.gocha.ai/admin/login -d 'email=a@b.c&password=x'
# 419 (no CSRF token)
```

Then, in a browser: sign in, set up the authenticator, see the dashboard, open the audit
log and find your own `auth.login` row. Check the app still works in another tab of the
same browser (signed in there, open a chat): the two sessions are separate.

The usual smoke checks (`/api/health`, `/api/version`, `/`, `/api/meta`) are unchanged.

## 6. Settings (`.env`, all optional)

| Key | Default | Meaning |
|---|---|---|
| `ADMIN_PANEL_ENABLED` | `true` | `false`: every `/admin` URL answers 404 |
| `ADMIN_SESSION_SECURE` | `true` | Keep `true` on the server. `false` only for local HTTP development |
| `ADMIN_IDLE_MINUTES` | `15` | Signed out after this long without a request |
| `ADMIN_SESSION_MAX_MINUTES` | `480` | Longest session |
| `ADMIN_LOGIN_MAX_ATTEMPTS` | `5` | Wrong passwords or codes before a lock |
| `ADMIN_LOGIN_LOCKOUT_MINUTES` | `15` | Length of the lock |
| `ADMIN_TOTP_ISSUER` | `Gocha Admin` | Name shown in the authenticator app |
| `ADMIN_SESSION_COOKIE` | `gocha_admin_session` | Cookie name |

Run `php artisan config:cache` after a change (the deploy script does).

Notes:

- Admin sessions use the same driver as the app's (`SESSION_DRIVER=file`) but their own
  folder, `storage/framework/admin-sessions`. The deploy script creates it and leaves it
  alone on later deploys; the app also creates it on first use. Nothing to set up.
- Authenticator keys are encrypted with `APP_KEY`. **Rotating `APP_KEY` makes every
  admin's authenticator unreadable**: run `gocha:admin-reset-2fa` for each admin after a
  rotation.
- The server clock must be right (NTP): codes are time based.

## 7. If something is wrong

| Problem | Do |
|---|---|
| `/admin` shows the Gocha app | The nginx rule is missing or nginx was not reloaded (section 2) |
| An admin is locked out | Wait 15 minutes, or `gocha:admin-create {email}` to set a new password |
| Lost phone and no recovery codes | `gocha:admin-reset-2fa {email}` after confirming identity |
| An admin account may be compromised | `gocha:admin-disable {email}` (signs out at once), then read `/admin/audit` filtered by that email |
| Turn the whole admin off | `ADMIN_PANEL_ENABLED=false`, `php artisan config:cache` |
| "Codes never work" | Check the server time (`timedatectl`) and the phone's time |
| Signed out on the account page | 3 wrong current passwords or codes in one session sign it out (audit `account.reauth_locked`). Sign in again |
| Setup key changed after signing in again | Expected: each password step makes a new key until a code confirms one. Use the key on the current page |

## 8. Pages (3-17)

Design: `docs/design/admin.md` section 10.

- The deploy runs migration `2026_12_23_000001_add_admin_moderation_fields` (nullable
  columns on `business_listings`, `users`, `content_reports`) and
  `2026_12_23_000002_add_password_change_required_to_admin_accounts` (one boolean on
  `admin_accounts`, default false). Nothing else to set up.
- **Before rolling back `2026_12_23_000001`**: its columns go, but the status values it
  introduced stay in the string columns. First unsuspend every suspended listing
  (Businesses, filter `suspended`, Unsuspend; or set `status = 'approved'` and clear
  `suspended_at`, `suspended_by_user_id`, `suspension_reason` in one statement), and move
  every `dismissed` report to a status the old code knows (`resolved`; note it in the audit
  log by hand). Otherwise the old code shows suspended listings as an unknown state the
  owner cannot leave, and `dismissed` reports fall out of every filter. Enable disabled
  users first too if their lock-out must survive in another form: the rollback drops
  `users.disabled_at`, which lets them sign in again.
- Optional: `ADMIN_DOCUMENT_URL_MINUTES` (default 5), how long the signed link to a
  verification document works. It also needs an admin session, so a copied link is useless
  outside the admin.
- **Fees** and **Payouts** read the 3-14 payment tables; nothing to configure. With
  payments switched off they show the default fee and empty payout tables.
- After the deploy, in a browser: open Businesses, Verifications (open one document),
  Reports, Users (look yourself up), Orders and Admins, then find the rows in the audit log
  (`verifications.document_viewed` for the document).

| Problem | Do |
|---|---|
| A business must disappear now | Businesses → open it → Suspend with a reason. Its open orders stay with the owner |
| A user must be locked out now | Users → look up → Disable with a reason (admin role). Their tokens are revoked at once, their realtime events stop, they leave any call, and a web admin sign-in they have is turned off (audited `admins.disabled`) |
| A disabled user's admin sign-in must come back | Enable the user (Users), then turn the sign-in on (Admins). Enabling the user alone leaves it off. Nobody can enable their own user |
| Disable is refused for the review account | On purpose: the Google Play / App Store review sign-in must keep working |
| An admin lost their phone | Admins → Reset two-step (after confirming who they are; it asks for your own password), or `gocha:admin-reset-2fa` |
| Creating an admin or resetting two-step says "Your password is not right" | Both ask for your own password again. 3 wrong entries in a session sign it out (`account.reauth_locked`), and 5 tries a minute are allowed (`admin-reauth`) |
| A new admin only sees their account page | Expected: a sign-in made on the Admins page must choose its own password at the first sign-in. Sign-ins made with `gocha:admin-create` are not forced |
| The app's fee screen or a script used `PUT /api/admin/payments/fee` | Removed in the 3-17 review (no 2FA, no audit). Change the fee on the Fees page |
| A document link says 403 | It is older than 5 minutes: reload the verification page |
