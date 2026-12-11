# Web admin foundation (3-16)

The staff admin at `https://app.gocha.ai/admin`. This task builds the base: sign-in with
mandatory two-step codes, roles, the audit log, a dashboard and the pattern for pages.
3-17 builds the pages (fees, businesses, verifications, reports, orders, payouts, users)
on top. Server steps are in `docs/ops/admin.md`.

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
| `reports.view`, `reports.handle` | yes | yes |
| `users.view`, `users.handle` | yes | yes |
| `businesses.view`, `businesses.manage` (approve, reject, suspend) | yes | no |
| `verifications.view` (requests and private documents), `verifications.manage` | yes | no |
| `fees.view`, `fees.manage` | yes | no |
| `orders.view`, `payouts.view` | yes | no |
| `audit.view` | yes | no |

Support is limited to what the task names (reports and users). If support should also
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
- Until 3-17 adds an "admins" page these commands are the only way to manage admins.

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

- The pages themselves (3-17), including an "admins" page to manage sign-ins in the UI.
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
