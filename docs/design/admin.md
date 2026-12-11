# Web admin (3-16 foundation, 3-17 pages)

The staff admin at `https://app.gocha.ai/admin`. 3-16 built the base: sign-in with
mandatory two-step codes, roles, the audit log, a dashboard and the pattern for pages.
3-17 built the pages on top (businesses, verifications, reports, users, orders, fees,
payouts, admin sign-ins): section 10. Server steps are in `docs/ops/admin.md`.

## 0. Summary

| Topic | Decision |
|---|---|
| Tool | Plain Laravel: Blade views and controllers. No new packages. Filament was installed once and removed (section 1) |
| Where | `/admin` on the same Laravel app and host. Server-rendered. No JavaScript, no asset files |
| Sign-in | Email + password, then a 6-digit authenticator code (TOTP). Set up at the first sign-in. 8 recovery codes, stored hashed |
| Session | Its own cookie `gocha_admin_session`: path `/admin`, Secure, HttpOnly, SameSite=Strict, ends with the browser. 15 minutes idle, 8 hours at most |
| Separation | Own session store, own `admin` guard, own `admin_accounts` table. Nothing shared with the app's Sanctum session, device tokens or the review login |
| Roles | `admin` and `support`, one map in `App\Admin\AdminPermission` |
| Audit | `admin_audit_log`, insert only. The model and database triggers both refuse update and delete |
| API gate | `EnsureAdmin` (`users.is_admin`) is unchanged and still guards `/api/admin/*` |
| First admin | `php artisan gocha:admin-create {email}` asks for the password |

## 1. Tool choice

The plan recommended Filament. `composer require filament/filament` was run once, with no
token, and it **worked**. It was removed again for these reasons:

1. **It gives none of the security this task is about.** This app is on Laravel 10, which
   limits us to Filament 3. Filament 3 has no two-step sign-in (that came in Filament 4,
   which needs Laravel 11.28 or later). The authenticator, recovery codes, lockout, idle
   timeout, separate session, roles and audit log are custom code either way.
2. **It works against the cookie rules.** Filament is built on Livewire. Livewire posts to
   `/livewire/update` and loads its script from `/livewire/...`, outside `/admin`, and
   Filament publishes its CSS and JS into `public/`, the folder the web app bundle is
   copied to. A cookie limited to `/admin` would not reach those URLs, so every one of
   them needs moving, plus more nginx rules. Its pages also need inline scripts, so the
   strict content policy used here (no scripts at all) is not possible.
3. **Size of the change.** The install added 24 production packages and updated 40
   existing ones, among them `laravel/framework`, the Symfony HTTP packages and Guzzle.
   That is a lot to take on in the phase that also adds payments, and the server's own
   `composer install` would have to download all of them.
4. Filament 3 is the previous major version.

Cost of this choice: 3-17 writes its tables and forms as Blade views. Section 7 gives the
pattern, a layout, a pager partial and a test helper to keep that short.

The sign-in layer does not depend on the page layer. If Filament is wanted later (for
example after a move to Laravel 11+), it can be mounted behind the same middleware.

## 2. What is where

| Part | File |
|---|---|
| Settings | `config/admin.php` |
| Tables | `database/migrations/2026_12_21_000001_create_admin_tables.php` |
| Routes | `routes/admin.php` (registered in `RouteServiceProvider` with group `admin.web`, prefix `/admin`, name prefix `admin.`) |
| Middleware groups | `admin.web`, `admin.panel` and alias `admin.can` in `app/Http/Kernel.php`; classes in `app/Http/Middleware/Admin/` |
| Guard | `admin` in `config/auth.php`, driver `admin-session` defined in `AuthServiceProvider` |
| Session store | `App\Admin\AdminSessionManager` |
| Sign-in rules | `App\Admin\AdminAuthService`, `App\Admin\Totp` |
| Roles | `App\Admin\AdminPermission` |
| Audit | `App\Admin\AdminAudit`, `App\Models\AdminAuditLog` |
| Menu | `App\Admin\AdminNav` |
| Controllers | `app/Http/Controllers/Admin/` |
| Views | `resources/views/admin/` |
| Commands | `gocha:admin-create`, `gocha:admin-reset-2fa`, `gocha:admin-disable` |
| Tests | `tests/Feature/Admin/`, helper `tests/Support/ActsAsAdmin.php` |

### Tables

**`admin_accounts`**: one web admin sign-in. `user_id` (unique, the person's Gocha user;
deleting the user deletes the sign-in), `email` (the sign-in name), `role`, `password`
(hash), `totp_secret` (encrypted with `APP_KEY`), `totp_confirmed_at`, `totp_last_step`,
`recovery_codes` (JSON list of hashes), `failed_attempts`, `locked_until`, `auth_version`,
`password_changed_at`, `last_login_at`, `last_login_ip`, `disabled_at`. The email is copied
when the sign-in is created: a later change of the app email does not change it.

**`admin_audit_log`**: section 5.

## 3. Sign-in

```
GET  /admin/login          form
POST /admin/login          email + password            → "pending" state, not signed in
GET  /admin/two-factor     code form, or the setup page at the first sign-in
POST /admin/two-factor     6-digit code or a recovery code → signed in
POST /admin/two-factor/setup   first code from the new authenticator → recovery codes shown once → signed in
POST /admin/logout
```

- **Password step.** The password is checked against `admin_accounts.password`, never
  against `users.password`. One message for every failure (unknown email, wrong password,
  disabled, locked). Every path costs exactly one `Hash::check`: unknown, disabled and
  locked emails are checked against `AdminAuthService::DUMMY_HASH`, a constant bcrypt
  hash at cost 12 (the `BCRYPT_ROUNDS` default; replace the constant if that changes).
  Nothing calls `Hash::make` per request. A correct password writes `auth.password_ok`.
- **Pending state.** A correct password signs nobody in. The session only holds
  `admin.pending` (account, time, `auth_version`) for 10 minutes. Only the two-factor
  pages accept it.
- **Authenticator (TOTP).** RFC 6238: SHA-1, 6 digits, 30 seconds, one step of clock drift
  each way. A code is accepted once: the time step is stored and only a later step passes.
- **Setup at first sign-in.** An account without a confirmed authenticator gets the setup
  page: a key to type into the app, or a link that opens the app on a phone. There is no
  QR code, because that needs a package or a script and the admin has neither.
  - The key is made for this pending session and kept only there
    (`admin.totp_candidate`, encrypted with `APP_KEY`). A new password step starts a new
    session and so a new key.
  - The account gets the key only when a code from it is confirmed
    (`AdminAuthService::confirmEnrolment`, under the row lock). An account that already
    has a confirmed key is refused, so a second pending session cannot replace it.
    Before confirmation nothing is written to the account.
- **Recovery codes.** 8 codes, 50 random bits each, shown once in the response that
  creates them, stored only as hashes. Using one removes it. New codes can be made on the
  account page (needs a current code).
- **Lockout.** Every wrong password, code or recovery code counts. 5 in a row lock the
  account for 15 minutes (`ADMIN_LOGIN_MAX_ATTEMPTS`, `ADMIN_LOGIN_LOCKOUT_MINUTES`). The
  count resets only after a complete sign-in, so a known password does not buy more code
  guesses.
  - Every check runs in `AdminAuthService::attempt()`: one transaction with a row lock on
    the account reads the lock state, checks the secret and counts a failure. Parallel
    guesses wait for each other, so no more than 5 are ever checked
    (`AdminLockoutConcurrencyTest`, 12 processes at once, MySQL/MariaDB only).
- **Rate limits** (on top): sign-in 10 a minute per IP and 5 a minute per email; the code
  step 10 a minute per IP and 10 a minute per account that passed the password step
  (`two_factor_per_account_per_minute`). Answer: 429.
- **Re-checks on the account page.** The current password (password change) and a current
  code (new recovery codes) are limited to 5 a minute per account (`admin-reauth`). Wrong
  entries are counted in the session; the 3rd signs the session out
  (`admin.reauth.max_failures`, audit `account.reauth_locked`). A right entry resets the
  count.
- **Signed in.** After the second step the `admin` guard logs the account in, the session
  gets a new id and the mark `admin.2fa` (account, time, `auth_version`).

### Every page needs finished 2FA

All pages except the five sign-in routes are in the `admin.panel` group:

1. `AuthenticateAdmin`: a signed-in, active account; idle and absolute timeouts.
2. `EnsureAdminTwoFactor`: the session's `admin.2fa` mark must be for this account and
   its current `auth_version`, and the account must have a confirmed authenticator.
   Otherwise the session ends.
3. `AuditAdminMutations`: section 5.

The guard login happens only after the second step, and the mark is checked again on each
request. Either one alone would be enough; both are kept on purpose.

`auth_version` goes up on a password change, a 2FA reset, a role change through the
command and a disable. Every older session then fails check 2. The account is read from
the database on each request, so a disable or a role change applies at once.

### Session and cookie

- `StartAdminSession` starts a **second session store** with the same driver as the app's
  (file today) but its own cookie. `config/session.php` is untouched.
- With the file driver, admin sessions are in their own folder
  (`storage/framework/admin-sessions`). Laravel's session clean-up deletes every file
  older than the store's lifetime; in the app's folder that would delete every app web
  session older than 8 hours. With any other driver the storage is shared with the app,
  so the admin store runs no clean-up at all (the app's own clean-up removes old rows).
- Cookie: `gocha_admin_session`, `Path=/admin`, `Secure`, `HttpOnly`, `SameSite=Strict`,
  no expiry date (ends with the browser), encrypted like every Laravel cookie.
- Idle timeout 15 minutes (`ADMIN_IDLE_MINUTES`), absolute 8 hours
  (`ADMIN_SESSION_MAX_MINUTES`), both checked per request.
- During an admin request the container's `session` and `session.store` point at the
  admin store, so `@csrf`, `session()`, `old()`, `back()` and validation redirects all use
  it. They are put back afterwards.
- **CSRF.** `VerifyAdminCsrfToken` on every admin route, no exceptions. It accepts the
  `_token` field or the `X-CSRF-TOKEN` header. It does not set an `XSRF-TOKEN` cookie and
  does not accept the `X-XSRF-TOKEN` header.
- **Headers** on every admin response (`AdminBoundary`): a content policy with
  `default-src 'none'` (no scripts; styles only with the request's nonce),
  `frame-ancestors 'none'`, `X-Frame-Options: DENY`, `Referrer-Policy: same-origin`,
  `Cache-Control: no-store`, `X-Robots-Tag: noindex`.
- `ADMIN_PANEL_ENABLED=false` makes every `/admin` URL answer 404.

### No effect on the app, Sanctum or the review login

- The app's web session uses the `web` guard and the cookie from `config/session.php`
  (path `/`). The admin uses the `admin` guard and its own cookie (path `/admin`), which
  the browser never sends to `/api`.
- `/api/*` never reads the admin session: a full admin sign-in is still `401` on
  `/api/me`. `/admin` never reads the app session or a device token.
- The admin sets no `XSRF-TOKEN` cookie. That name belongs to the app's web session on
  this host; overwriting it would cause a `419`, which the app treats as "signed out".
- The default guard is not changed during admin requests.
- The Google Play review login (`POST /api/auth/review/login`) is untouched. Its password
  is not an admin password: the review user has no `admin_accounts` row. Tested in
  `AdminAuthTest::test_admin_session_and_app_session_do_not_mix`.

## 4. Roles

`App\Admin\AdminPermission` is the only place that says who may do what. A permission
that is not in a role's list is refused. An unknown role has no permissions.

| Permission | admin | support |
|---|---|---|
| `dashboard.view`, `account.self` | yes | yes |
| `reports.view`, `reports.handle` (close with a note) | yes | yes |
| `users.view` (lookup and detail) | yes | yes |
| `users.disable` (disable, enable; 3-17) | yes | no |
| `businesses.view`, `businesses.manage` (approve, reject, suspend, unsuspend) | yes | no |
| `verifications.view` (requests and private documents), `verifications.manage` | yes | no |
| `fees.view`, `fees.manage` | yes | no |
| `orders.view`, `payouts.view` | yes | no |
| `audit.view` | yes | no |
| `admins.view`, `admins.manage` (admin sign-ins; 3-17) | yes | no |

3-17 replaced `users.handle` (support and admin, unused) with `users.disable` (admin only):
the task made disabling a user an admin action.

Support is limited to what the task names (reports, and looking users up). If support should also
read businesses or orders, add the `*.view` permission to the support list: one line, and
`AdminRolesTest::test_permission_map` must be updated with it.

Use: `->middleware('admin.can:'.AdminPermission::FEES_MANAGE)` on the route. For a check
inside a page: `$this->admin($request)->allows(AdminPermission::X)`. A refusal answers
403 and writes an `access.denied` audit row. A route in the panel group without
`admin.can`, or with a misspelt permission, fails a test (and a misspelt one answers 500,
never the page).

### The old admin flag

- `users.is_admin` and `EnsureAdmin` (alias `admin`) are **unchanged**. They guard
  `/api/admin/*`, which the app's `AdminReviewScreen` uses.
- The web admin does not read `is_admin`, and a web admin sign-in does not set it. The API
  flag gives approve and document access after an app sign-in with no second step, so it
  is granted on its own, with `gocha:admin {email}`.
- Existing `is_admin` users get no web admin sign-in automatically (they have no password
  or authenticator). Create one with `gocha:admin-create`.
- `gocha:admin {email} --revoke` now also turns off that person's web admin sign-in when
  its role is `admin`. A `support` sign-in never depended on the flag and is left alone.

## 5. Audit log

`admin_audit_log`: `admin_account_id`, `actor_email`, `actor_role` (copied, so the row
still reads after the account is gone), `action`, `target_type`, `target_id`, `before`,
`after` (small JSON summaries), `ip`, `user_agent`, `correlation_id`, `created_at`. No
foreign keys and no `updated_at`.

- **Writing.** `AdminAudit::record($action, $target, $before, $after)`. `$target` is a
  model or `[type, id]`.
- **No secrets.** `before` and `after` pass through `AdminAudit::sanitize()`: keys that
  name a password, secret, token, code, key, cookie or card number become `[redacted]`.
  The key is split into words (snake, kebab, camel case) and matched whole
  (`AdminAudit::isSecretKey`): `new_password`, `totpSecret`, `X-Api-Key`,
  `recovery_codes`, `verificationCode` are redacted; `passport`, `footprint`,
  `currency_code`, `codes_left` are not. Strings are cut at 300 characters; depth and
  size are limited. Pass only the fields that changed, never a whole model.
- **Every changing request leaves a row.** `AuditAdminMutations` runs on all panel routes.
  If a request other than GET/HEAD/OPTIONS finishes and the page wrote no row, it writes
  `request:<route name>` with the method, status and the first route parameter as target.
  This is a safety net. Pages still write their own row, because only the page knows the
  before and after.
- **Also recorded:** accepted password step (`auth.password_ok`), sign-in, failed sign-in
  step, lockout, refused sign-in (locked or disabled), 2FA setup, wrong re-checks on the
  account page and the sign-out they cause, recovery code use, sign-out, password change, new recovery codes,
  refused permission, and the artisan commands (actor `artisan`, with the OS user).
  Failed sign-ins for an email with no admin account are not recorded (anyone could fill
  the table); the rate limit covers them.
- **Sensitive reads.** GET requests are not recorded automatically. A page that shows
  private data (a verification document) must call `record()` itself.
- **Append-only, two layers.**
  1. `AdminAuditLog` throws on update and delete. There is no route that changes a row.
  2. Database triggers refuse `UPDATE` and `DELETE` on the table (SQLite in tests,
     MySQL/MariaDB in production), so the query builder and raw SQL are refused too.
  - If the database user may not create triggers, the migration still succeeds and logs a
    warning; layer 1 still applies and the audit page shows a warning.
    `docs/ops/admin.md` has the check and the fix.
  - Not covered: `TRUNCATE`, `DROP TABLE`, and anyone with direct database access who
    drops the triggers. The nightly encrypted backup (1A-19) is the record for that case.
- **Viewer.** `/admin/audit` (admin role): newest first, 50 a page, filters for admin
  email, action prefix, target type and id, and dates.
- No retention job. Rows are kept.

## 6. Commands

```bash
# First admin (and any later one). The user must already exist in Gocha.
php artisan gocha:admin-create owner@example.com              # role admin
php artisan gocha:admin-create helper@example.com --role=support

# Lost phone: remove the authenticator and recovery codes.
php artisan gocha:admin-reset-2fa owner@example.com

# Turn a sign-in off (signs the person out at once), or back on.
php artisan gocha:admin-disable helper@example.com
php artisan gocha:admin-disable helper@example.com --enable
```

- `gocha:admin-create` asks for the password twice and hides the typing. There is no
  password argument or option, so it never lands in shell history or the process list.
  At least 12 characters.
- Run on an existing sign-in, it asks for confirmation, then sets a new password and the
  given role, re-enables the account, and signs out its sessions. The authenticator stays.
- The person must have a Gocha user with that email first: they sign in to the app once,
  or run `gocha:provision-user {email}`.
- After `gocha:admin-reset-2fa`, the password alone starts a new setup at the next
  sign-in. If the password may be known to someone else, reset it too.
- Every command writes an audit row.
- The Admins page (3-17, section 10.8) does create, disable / enable and reset 2FA from
  the web through the same `App\Admin\AdminAccountManager`. A new password or role for an
  existing sign-in is still only `gocha:admin-create`.

## 7. How to add a page (for 3-17)

Example: a reports page.

1. **Route**, in `routes/admin.php` inside the `admin.panel` group, with its permission
   and a name. No closures (production caches routes).

   ```php
   Route::get('reports', [ReportController::class, 'index'])
       ->middleware('admin.can:'.P::REPORTS_VIEW)->name('reports');
   Route::post('reports/{contentReport}/resolve', [ReportController::class, 'resolve'])
       ->middleware('admin.can:'.P::REPORTS_HANDLE)->name('reports.resolve');
   ```

   The menu and dashboard entries already exist in `AdminNav` under the names
   `admin.reports`, `admin.users`, `admin.businesses`, `admin.verifications`, `admin.fees`,
   `admin.orders`, `admin.payouts`. They turn into links when a route with that name exists.

2. **Controller** in `app/Http/Controllers/Admin/`, extending `AdminController`.
   `$this->admin($request)` is the signed-in `AdminAccount`; `->user_id` is their Gocha
   user id (for columns such as `resolved_by_user_id`).

   ```php
   public function resolve(Request $request, ContentReport $contentReport, AdminAudit $audit): RedirectResponse
   {
       $admin = $this->admin($request);

       DB::transaction(function () use ($contentReport, $admin, $audit) {
           $before = ['status' => $contentReport->status];
           $contentReport->update(['status' => 'resolved', 'resolved_by_user_id' => $admin->user_id, 'resolved_at' => now()]);
           $audit->record('reports.resolved', $contentReport, $before, ['status' => 'resolved']);
       });

       return back()->with('admin_notice', 'Report resolved.');
   }
   ```

   - Change and audit row go in one transaction.
   - Action names: `<area>.<what happened>`, for example `fees.changed`,
     `businesses.suspended`, `verifications.document_viewed`.
   - Reuse the service the API uses (for example the one behind
     `AdminBusinessListingController`) so both paths apply the same rules.

3. **View** in `resources/views/admin/`, `@extends('admin.layout')`, sections `title` and
   `content`. Forms use `method="post"` and `@csrf`. Lists use `simplePaginate()` and
   `@include('admin.partials.pager', ['rows' => $rows])`. Flash a message with
   `->with('admin_notice', '...')`; validation errors show automatically.
   - No `<script>`, no inline `style=""`, no external files: the content policy blocks
     them. Add CSS classes to the `<style>` block in the layout.
   - Escape everything with `{{ }}`. Never `{!! !!}` with user data.
   - Private documents: link to the existing signed media URL
     (`App\Services\Media\PrivateMedia`), and record the view.

4. **Test** with `Tests\Support\ActsAsAdmin`:

   ```php
   $this->signInAdmin($this->makeAdmin('support'));
   $this->adminPost("/admin/reports/{$report->id}/resolve")->assertRedirect();
   $this->assertDatabaseHas('admin_audit_log', ['action' => 'reports.resolved', 'target_id' => (string) $report->id]);

   $this->adminGet('/admin/fees')->assertForbidden();   // support is refused
   ```

   CSRF is enforced in tests, so use `adminPost()` (it adds the token). Validation errors
   are in the admin session: use `assertAdminErrors('field')`, not
   `assertSessionHasErrors()`.

Checks that run on every new route without extra work: sign-in and 2FA required, a known
`admin.can` permission present, CSRF required, an audit row for every changing request.

## 8. Tests

`tests/Feature/Admin/` (51 tests): the sign-in flow, setup, single use of codes and
recovery codes, lockout, rate limits, timeouts, refusal of non-admins and disabled
accounts, CSRF on every changing route, cookie attributes, separation from the app session
and the review login, session clean-up that leaves app sessions alone, the role map and refusals, the unchanged API gate, audit rows,
secrets removed, append-only at both layers, the viewer and the commands. Added after the
PR #99 review (`AdminAuthHardeningTest`, `AdminLockoutConcurrencyTest`): two pending
sessions get different setup keys and nothing is stored before confirmation; the
password step is audited; one `Hash::check` and no `Hash::make` for unknown, disabled and
locked emails; the check runs on the locked fresh row; parallel wrong passwords check no
more than the limit; the code step limit per account; re-checks throttled and signing the
session out; whole-word redaction.

Mutation check (each change below was made in the code and the suite failed, then the
change was undone): 2FA middleware passes everything, removed from the group, account id
/ `auth_version` / confirmed authenticator not compared; role middleware passes
everything or inverted; map allows everything; support given `fees.manage`; unknown
permission not refused; CSRF off; audit safety net off; code replay allowed; recovery code
not used up; lockout off; locked or disabled account accepted; password step resets the
failure count; idle or absolute timeout off; audit model or triggers removed; secrets not
redacted; `XSRF-TOKEN` cookie added; cookie not strict or path `/`; session bindings not
restored; admin sessions stored in the app's folder; accepted password still valid after
the account was disabled, locked or changed; guard login at the password step; API
`EnsureAdmin` weakened. After the PR #99 review: setup key written when the page is shown,
written before the code is checked, one key shared by every session, a confirmed key
replaceable (each fails a test); `Hash::make` per request for an unknown email; row lock
removed from `attempt()` (the concurrency test sees 12 checked guesses instead of 5);
re-check sign-out removed; re-check throttle removed; substring redaction; 2FA limiter
keyed by IP only. One change survives by design: the code-replay check exists twice
(in memory and as an atomic database update) and removing only the in-memory one changes
nothing.

## 9. Not done here

- No QR code at setup (key entry or phone link instead).
- No IP allow-list in the app. nginx can add one for `/admin` (`docs/ops/admin.md`).
- No email alert on lockout or new sign-in.
- Anyone who knows an admin's email can keep that account locked by sending wrong
  passwords (5 a minute is enough). The lock is the price of stopping guessing. An nginx
  IP allow-list for `/admin` removes this.
- No "sign out everywhere" button; a password change or the disable command does it.
- Not run in a browser against nginx: the nginx rule is written but not applied.
- The triggers run on a local MySQL 9.6 and, in CI, on MariaDB 10.11 as root (the job
  "API row-lock tests (MariaDB)" runs `tests/Feature/Admin`). Whether the server's database
  user may create triggers is only known at the first deploy (`docs/ops/admin.md` section 4).
- 3-17 leftovers: section 10.10.

## 10. Pages (3-17)

All server-rendered Blade under `/admin`, built with the section 7 pattern: a route with
`admin.can`, a controller extending `AdminController`, the change and its audit row in one
transaction, `@csrf` on every form, `{{ }}` everywhere, no script and no inline style.
Migration `2026_12_23_000001_add_admin_moderation_fields` adds only nullable columns.

**Middleware order.** `Kernel::$middlewarePriority` now puts `AuthenticateAdmin`,
`EnsureAdminTwoFactor`, `AuditAdminMutations` and `EnsureAdminPermission` before route model
binding. So a signed-out request for `/admin/businesses/5` goes to the sign-in page without
reading row 5, a wrong role is refused before the row is read, and a changing request for a
missing row is still audited. The API order is unchanged (none of these run there).

| # | Page | Who | Routes | Audit actions |
|---|---|---|---|---|
| 10.1 | Businesses | admin | `GET businesses`, `GET businesses/{id}`, `POST .../approve`, `.../reject`, `.../suspend`, `.../unsuspend` | `businesses.approved`, `.rejected`, `.suspended`, `.unsuspended` |
| 10.2 | Verifications | admin | `GET verifications`, `GET verifications/{id}`, `GET .../document` (signed), `POST .../approve`, `.../reject` | `verifications.approved`, `.rejected`, `.document_viewed` |
| 10.3 | Reports | support, admin | `GET reports`, `GET reports/{id}`, `POST .../close` | `reports.resolved`, `reports.dismissed` |
| 10.4 | Users | support (lookup), admin (disable) | `GET users`, `GET users/{id}`, `POST .../disable`, `.../enable` | `users.disabled`, `users.enabled` |
| 10.5 | Orders | admin | `GET orders` (`kind=orders|reservations`), `GET orders/{id}`, `GET reservations/{id}` | none (read only) |
| 10.6 | Fees | admin | `GET fees`, `POST fees` | `fees.changed` |
| 10.7 | Payouts | admin | `GET payouts` | none (read only) |
| 10.8 | Admins | admin | `GET admins`, `POST admins`, `POST admins/{id}/disable`, `.../enable`, `.../reset-2fa` | `admins.created`, `.disabled`, `.enabled`, `.2fa_reset` |
| 4-01 | AI costs | admin | `GET ai`, `POST ai/breaker/reset` (password re-check) | `ai.breaker_reset`, `ai.breaker_reset_refused` (`docs/design/ai-pipeline.md` section 9) |

### 10.1 Businesses and suspension

List with a status filter and a search on name, slug or id; detail with owner, contact
fields, verification documents, open orders and bookings. Approve and reject (reason
required) only from `pending_review`, on the locked row, through `BusinessListingService`
(the service behind `/api/admin/business-listings`).

`suspended` is a new `BusinessListingStatus` value (the column is a string, no change
needed), with `suspended_at`, `suspended_by_user_id` and `suspension_reason`. Suspend only
from `approved`; unsuspend returns to `approved`. Rules:

- **Hidden and closed to new business.** Every public path already checks for `approved`,
  so a suspended listing is out of Discover and search, its page and catalog answer 404, a
  new business chat is 404, a customer cannot send in an existing business chat
  (`BUSINESS_CHAT_UNAVAILABLE`), and new orders and reservations are refused (404, and
  `BUSINESS_UNAVAILABLE` in `CommerceService`, which also covers submitting a draft).
- **Open orders stay workable by the owner** (the rule recommended by the task). The owner
  keeps answering in existing chats and moves, cancels or refunds open orders and confirms,
  declines or completes open bookings, exactly as before (`manageOrders` is owner-only and
  does not look at the status). Customers can still cancel their own unpaid orders and
  bookings. Unpaid orders are not cancelled by the suspension, but they take no payment:
  `OrderPaymentService::start` answers 409 `BUSINESS_UNAVAILABLE` for a business that is not
  approved, and the order expires on its normal payment timer (15 minutes). A payment the
  customer had already submitted before the suspension still completes through the webhook
  and becomes an open order for the owner. Nothing is refunded automatically.
- **Frozen for the owner.** The owner cannot edit, save as draft, submit, unpublish or apply
  an AI draft while suspended (`BusinessListingStatus::lockedForOwner()`), so they cannot
  leave the state on their own. Delete still works (account and business deletion are never
  refused). In the app the listing stays under Live with a "Suspended" label and the reason,
  so its Orders screen is still reachable.
- **Only unsuspend lifts it.** `approve` and `reject` refuse a suspended listing on every
  path, the app's `/api/admin` included.
- **No stale write over a suspension** (3-17 review). `BusinessListingService::approve`,
  `reject`, `unpublish`, `update`, `saveDraft` and `submitForReview` read the listing again
  under `lockForUpdate` and check and write that row in one transaction; the suspension
  check (`refuseIfSuspended`) reads the locked row. So an owner's unpublish or an
  `/api/admin` approve that read `approved` just before an admin suspended it is refused
  instead of overwriting `suspended`.
- **No calls either** (3-17 review). `CallService::start` applies
  `BusinessChatService::assertCustomerCanSend` to a business chat: the customer gets 403
  `BUSINESS_CHAT_UNAVAILABLE` for a business that is gone, not approved (suspended
  included) or has chat off, exactly like a message. The owner can still call the
  customer back, as they can still reply.

### 10.2 Verifications

Queue of `verification_submissions`: user identity documents and the 3-03 business
documents, filter by status and type, oldest pending first. Approve, or reject with a
reason, only while `pending`, on the locked row, through `VerificationService` (the service
behind `/api/admin/verifications`).

The document is read from the private disk by `VerificationController::document`, a route
inside the admin panel with `verifications.view` **and** `signed:relative`. The page builds
a relative URL signed for `admin.documents.url_ttl_minutes` (5, `ADMIN_DOCUMENT_URL_MINUTES`).
So the file needs both a signed-in admin with the permission and a fresh signature; the
link alone, or the session alone, gets nothing. Images (JPEG, PNG, GIF, WebP) are shown in
the page with `<img>` (the content policy allows `img-src 'self'`); a PDF opens in its own
tab; anything else (HEIC) downloads. Every serve writes `verifications.document_viewed`.
The admin response headers apply (`no-store`, no scripts, no framing). The app's
`/api/media/verification/{id}` link (6 hours, for `AdminReviewScreen`) is unchanged.

### 10.3 Reports

The `content_reports` table the app fills (`POST /api/reports`) already existed, so this is
the real queue, not a new feature. Filters by status (`open`, `resolved`, `dismissed`, all)
and reason; oldest open first. Close a report as resolved (action taken) or dismissed (no
breach) with a required note (`resolution_note`, new column; `dismissed` is a new status
value). `ContentReportService::close` is the one rule, also used by
`POST /api/admin/reports/{id}/resolve` now: an open report closes once, closing it again the
same way changes nothing, a closed report is not closed the other way. The API route is
idempotent for the app (3-17 review): resolving a report that is already closed, also one
dismissed on the web, answers 200 with the report as it is now (status `dismissed` stays);
nothing is overwritten. The app's `AdminReviewScreen` does not show reports today; the
answer is ready if it ever does. The page shows the
message excerpt the reporter sent with the report; no other message content.

### 10.4 Users

Lookup: digits = id; contains `@` = email prefix; `+` = phone prefix; otherwise username
prefix. The pages select a fixed column list: never the password hash, remember token,
any token value, message content or AI summaries. Token counts and last use are shown.

There was no way to disable a user, so 3-17 adds one (`users.disabled_at`,
`disabled_by_user_id`, `disabled_reason`, `App\Services\Auth\UserDisableService`):

- Disable deletes every Sanctum token of the user (device tokens included) and their push
  tokens, in one transaction with the audit row.
- Sign-in is refused: OTP verify answers 422 `ACCOUNT_DISABLED` after a correct code; the
  review login and an account switch answer 403 `ACCOUNT_DISABLED`; a device token of a
  disabled user is never valid (`DeviceTokenService::findValid`).
- `App\Http\Middleware\Authenticate` refuses a disabled user on every `auth:sanctum`
  request (the API, broadcasting auth, calls), so an app web session still in a session
  file ends at its next request (401, and the web session is invalidated).
- Refused: disabling yourself, and the configured store review account
  (`gocha.review_login.email`). Enable clears the fields; the person signs in again.
  Enable refuses yourself too (`UserDisableService::enable($user, $by)`).
- **Their web admin sign-in goes too** (3-17 review). `disable` turns off the person's
  `admin_accounts` row through `AdminAccountManager::setDisabled` (which raises
  `auth_version`) and writes `admins.disabled` (`after.because = user_disabled`) in the
  same transaction as `users.disabled`; it also does this when the user was already
  disabled, to repair an older disable. Independently, `AdminAccount::isActive()` is false
  while the linked user is disabled, so `AuthenticateAdmin` ends a live `/admin` session at
  its next page and the password step refuses it. Enabling the user leaves the admin
  sign-in off; the Admins page refuses to turn it on while the user is disabled, and
  refuses to create a sign-in for a disabled user.
- **Realtime stops at once** (3-17 review). An open socket is not closed by the server,
  but nothing more is sent to it: `ChatRealtime::audience()` drops disabled participants
  (messages, updates including order and booking cards, deletes, typing, receipts,
  conversation rows), `conversationChanged` with a fixed list and the "me" delete go
  through `User::withoutDisabled()`, and `CallRealtime::send` filters every call event the
  same way. Pushes need a push token, and those were deleted. The socket fails at its
  next channel auth or reconnect (`auth:sanctum` refuses them).
- **Out of every call** (3-17 review). After the commit, `CallService::endForDisabledUser`
  makes them leave each live call they are in (the hang-up path): a 1:1 call ends and its
  LiveKit room is deleted, a group call goes on and they are removed from the room. That
  cuts their media whatever join token they hold. A call that only rings for them runs to
  its ring timeout (they have no session to fetch a join token with). A failure here is
  reported and never undoes the disable.
- **No actor on the public sign-in routes** (3-17 review). A disabled user's web session
  can still sit in a session file on `POST /api/auth/otp/request|verify`,
  `/api/auth/switch` and `/api/auth/review/login`, which are outside `auth:sanctum`. There
  `AuthOtpController::optionalActor` / `requireActor`, the switch and the review login's
  "link current account" treat them as signed out: nothing is linked to them and their
  email or phone is never rewritten (link mode answers 401).
- Content, chats and businesses stay. A disabled owner's business is not suspended
  automatically: the page says to suspend it separately.

### 10.5 Orders

Read only: lists of orders and reservations with status, business and customer filters;
detail with lines, money, the fee copied on the order, and the status history from
`commerce_transitions` (the 3-10 audit trail), plus the 3-14 refunds and disputes (no
refund note, no Stripe ids). No admin route changes an order (a test checks that every
`admin/orders*` and `admin/reservations*` route is GET only).

### 10.6 Fees and 10.7 Payouts

Both pages read the 3-14 tables and models (PR #104, merged into `phase/3` while 3-17 was
open; the branch first had a "not installed" fallback, removed after the merge).

- **Fee**: current value, refund rule, history with who changed it, and a change (percent
  with up to two decimals, stored as basis points, plus "return the fee on refunds").
  Reads and changes go through 3-14's `App\Services\Payments\PlatformFeeSettings`: the
  newest row is current, before any row
  the config default (100 bps), 0 to `payments.max_fee_bps` (1000). A change is a new
  history row and an audit row `fees.changed` (before / after). It applies to orders
  created after it: 3-14 copies `fee_bps` / `fee_minor` / `fee_refundable` onto each order
  at creation, and nothing here touches orders. This page is the only way to change the
  fee: 3-14's `GET|PUT /api/admin/payments/fee` (`is_admin` only, no 2FA, no audit row)
  was removed in the 3-17 review; nothing in the app called either.
- **Payouts**: ledger totals per currency for 7 / 30 / 90 / 365 days (gross, Gocha fee,
  Stripe fee as Stripe reported it, net, not yet reconciled), totals per business, the
  connected accounts summary, the latest `stripe_payouts`, and open reconciliation
  issues. No Stripe call is made from the admin: it shows what the webhooks and the
  reconcile job recorded.

### 10.8 Admins

List of admin sign-ins (role, 2FA set up, last sign-in, locked, on / off). Create a new
sign-in for an existing Gocha user (email, role, password twice, at least 12 characters;
the password is never in the audit row), turn one off or on, reset its 2FA. The same
`AdminAccountManager` as the commands, so `auth_version` rises and sessions end the same
way. An admin cannot turn off or reset their own sign-in here.

**Step-up** (3-17 review). Create and reset-2fa ask for the acting admin's own password
again (`current_password`), with the account page's re-check rules: the routes use the
`admin-reauth` limiter (5 a minute per account), a wrong entry is audited
(`admins.create_refused`, `admins.2fa_reset_refused`), and the third wrong entry in a
session signs it out (`account.reauth_locked`).

**First password** (3-17 review). A sign-in created here gets
`admin_accounts.password_change_required` (migration
`2026_12_23_000002_add_password_change_required_to_admin_accounts`): after its first
sign-in and authenticator setup, `EnsureAdminTwoFactor` sends every page except the account
page, the password change and sign-out to the account page until it has chosen its own
password; the change clears the flag. Sign-ins made by `gocha:admin-create` are not
forced (the operator sets that password at the console).

### 10.9 Tests

`tests/Feature/Admin/AdminPagesTest.php` and `AdminModerationRulesTest.php`: support is
refused (403, audited) on every route its role lacks, with any id (role before binding);
CSRF on the new actions; every action writes its audit row; approve / reject / suspend /
unsuspend follow the status; suspension on Discover, page, catalog, new chat, customer
message, new order and booking, the owner's open order, the owner's edits, the API approve,
and unsuspend; the document only with an admin session, the permission and a valid
signature, and refused after 5 minutes; verification decisions once; reports closed with a
note, not reopened; a fee change is a new row, new orders take it and an earlier order
keeps its own; a suspended business takes no payment on an unpaid order until unsuspended;
disable revokes tokens and push tokens, refuses the old token, a web session, OTP sign-in
and the review login, and enable restores sign-in; admin sign-ins created, toggled and
reset, never on yourself; orders pages are read only. After the review: a disabled user's
admin session ends and the password step refuses it, disable turns off the admin sign-in
with its audit row, nobody enables themselves, no sign-in for a disabled user; realtime
events of every kind skip a disabled member, call events too, and disable ends their 1:1
call and removes them from a group call (`RealtimeTest`, `CallTest`); a stale `approved`
never overwrites `suspended` on unpublish, approve, reject, draft or submit; customers
cannot call a suspended or chat-off business; a disabled actor is no actor on the OTP,
switch and review-login routes, and the review login itself still works; the API report
resolve answers the current state; step-up on create and reset-2fa, sign-out after 3
wrong entries; a sign-in made on the page must change its password first; the fee API is
gone (`PaymentFeeTest` now changes the fee through `/admin/fees`). The 3-16 sweeps (sign-in and 2FA on
every page, CSRF and an audit row on every changing route, a known permission on every
route) cover the new routes automatically.

Mutation check after the review (each change made, the named test failed, the change
undone): `isActive()` ignoring the user; disable leaving the admin sign-in on; enable
allowing yourself; create allowing a disabled user; chat audience keeping disabled users;
`conversationChanged` fixed list keeping them; call events keeping them; disable leaving
calls alone; unpublish, approve or reject on the stale model; no business gate on call
start; a disabled OTP or review-login actor kept; reset-2fa without step-up; no forced
password change. Two survive by design: `saveDraft` and `submitForReview` on the stale
model, because a stale `approved` is already refused by their own status rules (the lock
is defence in depth).

### 10.10 Leftovers

- **In-app admin API has no 2FA or audit; gate or remove later.** `/api/admin/reports`,
  `/api/admin/business-listings/*/approve|reject` and `/api/admin/verifications/*/approve|reject`
  (used by the app's `AdminReviewScreen`) still need only `users.is_admin` and a Sanctum
  session, and write no `admin_audit_log` row. They follow the same service rules as the
  web pages (suspension, locked rows, verification once, report close), but a stolen app
  session of an `is_admin` user can act on them.
- An open realtime socket of a disabled user is not closed by the server; it only stops
  receiving (see 10.4).
- No live Stripe balance on the payouts page (the ledger only).
- Admin pages were checked in a local browser only, not behind nginx.
