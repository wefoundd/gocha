# Phase 3 release checklist (3-18)

Release of Gocha Business: business directory and chat, AI onboarding, photos, catalog, orders and reservations in chat, Stripe payments (switched off), web admin. Checked against `origin/phase/3` at `73a8c8e` (after #104 3-14, #108 3-15 web and #107 3-17 admin pages) on 2026-12-12. **(3-17)** marks what the admin pages added.

Nothing in this file has been run. Every server, console and store step is the owner's (marked **Owner**). Secrets are named, never valued. Do not read or copy `info.txt`.

Related runbooks, not repeated here: `docs/ops/payments-go-live.md` (Stripe test and live), `docs/ops/admin.md` (web admin), `docs/ops/server-runtime.md` (queue worker, Reverb, cron), `docs/ops/security-hotfix-svg.md` (`/storage/` rule), `docs/ops/private-media.md`.

## 0. What this release is, and what stays off

| Part | State at release | Switch |
|---|---|---|
| Discover → Businesses, business page, business chat (3-01, 3-02) | On | none |
| Verification document upload (3-03) | On | none |
| Catalog (3-09), photos by upload (3-07) | On | none |
| Orders and reservations, cards in business chats, owner Orders screen, Order history (3-10, 3-11, 3-12) | On. Reservations are free requests (`GOCHA_RESERVATION_PAYMENT=none`). A priced order can be placed but **not paid**: its card says "Payments are coming soon" and it expires after the payment window | `GOCHA_PAYMENTS_ENABLED` for paying |
| Stripe payments (3-14 server, 3-15 web sheet, owner Payments screen) | Built, **off**. Never run against Stripe. The native apps have **no payment sheet** (3-15 native waits on the owner-approved build check), so even with the switch on, iOS and Android answer "Payments are coming soon" | `GOCHA_PAYMENTS_ENABLED` |
| Website reader (3-04), photo import from the owner's website (3-07) | Built, off. Needs the `gocha-website-reader` worker | `GOCHA_WEBSITE_READER_ENABLED` |
| AI business draft, "Set up with AI" (3-05, 3-06) | Built, off. Never run against the real OpenAI API. Needs a real queue and the worker | `GOCHA_BUSINESS_EXTRACTION_ENABLED` |
| Web admin at `/admin` (3-16; pages in 3-17) | Built. Unreachable until the nginx rule is added and the first admin is created | `ADMIN_PANEL_ENABLED` (default true) |
| Google Business Profile import (3-08) | Not built. Application pack only | none |

**Earlier phases ride along.** `main` is still the v1.0.1 build: none of Phase 1A, 1B or 2 has been merged or deployed. If those phases have not shipped by the time `phase/3` merges into `main`, this release also carries their migrations and their rollout steps (`PROJECT_KNOWLEDGE.md` section 4, "Phase 1A rollout state"; calls stay off with `GOCHA_CALLS_ENABLED=false`). Whether they ship first, separately, is the owner's call (`docs/PLAN.md` 7.2).

## 1. Before merging `phase/3` into `main`

1. CI green on `phase/3` (`php artisan test`, Jest, tsc baseline, MariaDB job).
2. **Owner:** staging rehearsal with a production copy: `scripts/server/staging-refresh-db.sh`, then `GOCHA_DEPLOY_TARGET=staging GOCHA_DEPLOY_BRANCH=phase/3 GOCHA_SSH_KEY=... ./scripts/deploy-to-contabo.sh` (the script's staging default is still `phase/1a`, so the branch must be given). Staging installs no cron and gets no OpenAI or Stripe key from the deploy, so run the scheduled commands by hand there when testing orders.
3. **Owner:** a database backup of production right before the deploy (`docs/ops/encryption-at-rest.md` has the backup script; any dump will do).
4. **Owner:** the store steps in section 11 can be prepared in parallel; submit only after the server is deployed and the smoke checks pass, because review runs against production.

## 2. Migrations, in the order Laravel runs them

Laravel sorts by file name, so files with the same date run alphabetically. All Phase 3 migrations add tables, nullable columns or columns with a default; none rewrites existing rows. The deploy script runs them inside `artisan down` / `up` when any is pending.

| # | File | Task | What it does | Rollback note |
|---|---|---|---|---|
| 1 | `2026_12_17_000001_add_business_to_conversations` | 3-02 | `conversations.is_business`, `business_listing_id` (null on delete), unique (listing, customer) | Drops both columns. Business chats then fall back to plain DMs and mix with personal chats. Only before customers use business chat |
| 2 | `2026_12_17_000001_create_business_website_reads_table` | 3-04 | `business_website_reads` (skipped if the table exists) | Drops the table. Read results are disposable |
| 3 | `2026_12_20_000001_create_catalog_tables` | 3-09 | `catalog_items`, `catalog_option_groups`, `catalog_option_values` | Drops owners' catalogs. Item photos stay on the public disk under `catalog-items/` (orphaned). `order_lines` points at items, so roll back orders (7) first; plain reverse order does that |
| 4 | `2026_12_21_000001_create_admin_tables` | 3-16 | `admin_accounts`, `admin_audit_log` and two triggers that refuse UPDATE/DELETE on the log | Drops the triggers, then both tables: **the audit log is lost**. Export it first. After real admin use, prefer `ADMIN_PANEL_ENABLED=false` |
| 5 | `2026_12_21_000001_create_business_drafts_tables` | 3-05 | `business_drafts`, `business_draft_uploads` | Drops both. Upload files under `storage/app/private/business-drafts/` stay: delete that folder by hand |
| 6 | `2026_12_21_000001_create_business_photos_table` | 3-07 | `business_photos` (skipped if the table exists) | Drops the rows; files under `storage/app/public/business-photos/` stay. Listings fall back to their old cover/logo |
| 7 | `2026_12_21_000001_create_orders_tables` | 3-10 | `orders`, `order_lines`, `reservations`, `commerce_transitions` | **Deletes every order, reservation and audit trail.** Never once real orders exist. Use the switches instead |
| 8 | `2026_12_21_000002_add_contact_fields_to_business_listings` | 3-05 | `business_listings.phone`, `email`, `opening_hours` | Drops owner-entered contact data and hours |
| 9 | `2026_12_22_000001_add_message_to_orders` | 3-11 | `message_id` on `orders` and `reservations` (null on delete, unique) | Drops the link. The card messages stay in the chats but stop updating |
| 10 | `2026_12_22_000001_create_payments_tables` | 3-14 | `business_stripe_accounts`, `platform_fee_settings`, payment columns on `orders`, `order_refunds`, `order_disputes`, `stripe_payouts`, `stripe_events`, `payment_ledger`, `payment_reconciliation_issues` | **Never after a live payment**: it deletes the ledger and refund state Stripe reconciles against. Use `GOCHA_PAYMENTS_ENABLED=false` |
| 11 | `2026_12_22_000002_add_payment_claims_and_onboarding_nonce` | 3-14 | `stripe_events.claim_token`, `business_stripe_accounts.onboarding_refresh_hash` / `_expires_at` | Drops the columns. Roll back with 10, never alone while 3-14 code runs |
| 12 | `2026_12_23_000001_add_admin_moderation_fields` | 3-17 | `business_listings.suspended_at`, `suspended_by_user_id`, `suspension_reason`; `users.disabled_at`, `disabled_by_user_id`, `disabled_reason`; `content_reports.resolution_note` | Drops the columns, but the `suspended` listing status and `dismissed` report status stay in their string columns. **First** unsuspend every suspended listing and move `dismissed` reports to `resolved`, and decide about disabled users (they can sign in again after the rollback): `docs/ops/admin.md` section 8 |
| 13 | `2026_12_23_000002_add_password_change_required_to_admin_accounts` | 3-17 | `admin_accounts.password_change_required` (default false) | Drops the column; an admin created on the Admins page is then no longer forced to choose a new password |

How to roll back:

- Often no schema rollback is needed: the old code runs fine against the new tables (they only add tables and columns). Deploy the old code and leave the schema.
- If the schema must go too: `php artisan down`, roll back the migrations **while the new code is still on the server** (`migrate:rollback` needs the migration files), deploy the old code, `php artisan up`. New code must not serve requests against rolled-back tables.
- Use `php artisan migrate:rollback --step=N` with the exact number of Phase 3 migrations to undo. A plain `migrate:rollback` undoes the whole last batch, which also contains every Phase 1A, 1B and 2 migration if they were deployed in the same run.
- Before any rollback in production, prefer the switches in section 3. They stop new activity without deleting records.
- Rehearse on staging with a production copy (section 1). `php artisan migrate --pretend` shows the SQL first.

## 3. Settings (`.env`) and their defaults

Names only. Defaults are the code's (`config/*.php`) when the key is missing; `.env.example` shows the main ones. Run `php artisan config:cache` after any change (the deploy does).

**Payments (3-11, 3-14, 3-15), `config/orders.php`, `config/payments.php`**

| Key | Default | Notes |
|---|---|---|
| `GOCHA_PAYMENTS_ENABLED` | `false` | The one payments switch. Off: Pay disabled, payment and onboarding endpoints 404, orders carry no fee, the owner Payments screen is hidden. Webhooks, refunds and reconcile keep working. Published as `payments.enabled` in `/api/meta` |
| `GOCHA_PAYMENTS_REFUNDS_PAUSED` | `false` | Incident lever: holds the automatic refund job |
| `STRIPE_ACCOUNT_API` | `v2` | `v1` if Stripe test mode refuses v2 account creation (payments-go-live step 5) |
| `STRIPE_LIVEMODE` | empty | Empty: taken from the secret key. Events of the other mode are ignored |
| `GOCHA_PAYMENTS_COUNTRY` | `US` | Q13. Only `US` is in the allowed list in config |
| `GOCHA_PAYMENTS_CURRENCY` | `USD` | Q13 |
| `GOCHA_PAYMENTS_CURRENCIES` | `USD` | Comma list. Each needs a minimum charge in `config/payments.php` |
| `GOCHA_PAYMENTS_RETURN_URL` | `https://app.gocha.ai/` | Where the owner lands after Stripe onboarding |
| `GOCHA_PAYMENTS_DOMAIN` | `app.gocha.ai` | Payment method domain registered on each connected account (web Apple Pay / Google Pay) |
| `APPLE_PAY_MERCHANT_ID` | empty | Not secret. Only needed with the native sheet |
| `GOCHA_ORDER_PAYMENT_WINDOW_MINUTES` | `15` | How long an unpaid order holds stock or a slot |
| `GOCHA_ORDER_CREATE_PER_MINUTE` | `10` | Orders and reservations created per customer per minute |
| `GOCHA_RESERVATION_CAPACITY` | `1` | Overlapping bookings per service |
| `GOCHA_RESERVATION_PAYMENT` | `none` | Q12. `none` = free requests, `full` = paid in full through a linked order |

The fee (default 100 bps, max 1000) and the Q9 refund rule are not env keys: they live in `platform_fee_settings`, changed only on the web admin Fees page (`/admin/fees`, 3-17; the 3-14 API fee route was removed in the 3-17 review), and apply to new orders only.

**Business onboarding (3-04, 3-05, 3-07), `config/gocha.php`**

| Key | Default | Notes |
|---|---|---|
| `GOCHA_WEBSITE_READER_ENABLED` | `false` | Outbound fetches to owner-given URLs. Needs the `gocha-website-reader` worker and a non-`sync` queue (else `/api/meta` keeps `businessAi.websiteReader` false) |
| `GOCHA_WEBSITE_READER_BLOCKED_IPS` | empty (`.env.example`: `212.47.68.106`) | **Must** list this server's own public IPv4 and IPv6 before the reader is turned on |
| `GOCHA_WEBSITE_READER_PAGE_DELAY_MS` | `500` | |
| `GOCHA_WEBSITE_READER_PER_BUSINESS_PER_HOUR` / `_PER_USER_PER_HOUR` / `_GLOBAL_PER_HOUR` | `3` / `6` / `30` | |
| `GOCHA_BUSINESS_EXTRACTION_ENABLED` | `false` | Sends website text and owner menu files to OpenAI (owner's AI consent required). Needs the same worker and `OPENAI_API_KEY` |
| `GOCHA_BUSINESS_EXTRACTION_TEXT_MODEL` / `_VISION_MODEL` | `gpt-6-luna` / `gpt-6.1-terra` | |
| `GOCHA_BUSINESS_EXTRACTION_REASONING_EFFORT` | `low` | Empty = not sent |
| `GOCHA_BUSINESS_EXTRACTION_HOURLY_BUDGET` | `60` | Own OpenAI call budget |
| `GOCHA_BUSINESS_EXTRACTION_PER_BUSINESS_PER_HOUR` / `_PER_BUSINESS_PER_DAY` / `_PER_USER_PER_HOUR` / `_GLOBAL_PER_HOUR` | `3` / `10` / `6` / `30` | |
| `GOCHA_BUSINESS_EXTRACTION_RETENTION_DAYS` | `30` | Drafts and menu uploads deleted after this (or at once after apply) |
| `GOCHA_PDFINFO_PATH` | empty | Optional `pdfinfo` (poppler-utils) or `qpdf` path for PDF page counts. Empty: byte scan, which refuses PDFs it cannot count |
| `GOCHA_BUSINESS_PHOTOS_MAX` | `12` | Photos per listing |
| `GOCHA_BUSINESS_PHOTOS_IMPORT_PER_BUSINESS_PER_HOUR` / `_PER_USER_PER_HOUR` / `_GLOBAL_PER_HOUR` | `30` / `40` / `300` | Website image imports |
| `GOCHA_CATALOG_MAX_ITEMS` | `500` | Items per business |
| `GOCHA_BUSINESS_CHAT_NEW_PER_HOUR` / `_PER_DAY` | `10` / `30` | New business chats per customer |

**Web admin (3-16, 3-17), `config/admin.php`:** `ADMIN_PANEL_ENABLED` (`true`), `ADMIN_SESSION_SECURE` (`true`), `ADMIN_IDLE_MINUTES` (`15`), `ADMIN_SESSION_MAX_MINUTES` (`480`), `ADMIN_LOGIN_MAX_ATTEMPTS` (`5`), `ADMIN_LOGIN_LOCKOUT_MINUTES` (`15`), `ADMIN_TOTP_ISSUER` (`Gocha Admin`), `ADMIN_SESSION_COOKIE` (`gocha_admin_session`), and **(3-17)** `ADMIN_DOCUMENT_URL_MINUTES` (`5`). Details: `docs/ops/admin.md` section 6.

**Secrets (Infisical project `gocha`, names only).** New: `STRIPE_SECRET_KEY`, `STRIPE_PUBLISHABLE_KEY`, `STRIPE_WEBHOOK_SECRET_CONNECT`, `STRIPE_WEBHOOK_SECRET_PLATFORM` (test keys outside production, live keys only in `prod`). Reused: `OPENAI_API_KEY` (extraction), `GOOGLE_PLACES_API_KEY`. `scripts/deploy-to-contabo.sh` does **not** inject the Stripe keys (its allow-list is OpenAI, Places, Firebase and the review login): they go into the server `.env` by hand per `docs/ops/payments-go-live.md`, or the owner asks for the deploy script to be extended. Not needed while payments are off.

## 4. Queue workers

| Program | Queues | Phase 3 jobs | Needed for |
|---|---|---|---|
| `gocha-queue` | `default` | `Payments/RefundOrder`, `Payments/CancelOrderPaymentIntent`, `Push/SendCommercePushes` (plus the 1A/2 jobs) | Refunds and intent cancels once payments are on. Commerce pushes once push is on |
| `gocha-website-reader` (one process) | `website-reader,business-extraction` | `Business/ReadBusinessWebsite`, `Business/ImportBusinessPhoto`, `Business/ExtractBusinessDraft` | Website reader, website photo import, AI draft |

- Both programs are written by `scripts/server/provision-runtime.sh` (1A-02), which has **not** been run on production. Production still has `QUEUE_CONNECTION=sync` and no worker.
- With `sync`, `/api/meta` reports `businessAi` false and the AI and website features stay hidden; refunds would run inside the request (the job never throws, but the request waits on Stripe). So: **do not turn payments, the reader or extraction on until the worker runs and `php artisan gocha:queue-ping` passes** (`docs/ops/server-runtime.md`).
- Ordering, catalog, photo upload, verification upload and the admin need no worker.
- The deploy ends with `queue:restart` when the `gocha-queue` program exists; that signal restarts every worker, the reader included.

## 5. nginx

| Rule | State | Needed for |
|---|---|---|
| `location = /admin` and `location ^~ /admin/` to `index.php` | In `deploy/nginx/app.gocha.ai.conf.template` and the staging vhost. **Not on the server** | Without it `/admin` shows the app shell. Steps and rollback: `docs/ops/admin.md` section 2 |
| `location ^~ /storage/` with `nosniff`, sandbox CSP, `attachment` for `.svg`/`.html` | In the template. **Not on the server** | Business photos, catalog photos, logos and covers are served from `/storage/`. Steps: `docs/ops/security-hotfix-svg.md` |
| `/ws/` proxy | 1A-02, not on the server | Realtime only; order cards still update by polling without it |
| `client_max_body_size 100M` | On the server | Menu uploads (10 MB), verification documents (10 MB), photos (10 MB). PHP `upload_max_filesize` >= 20M and `post_max_size` >= 25M are set by `provision-runtime.sh` (not run yet; `inspect.sh` reports them) |

No rule is needed for Stripe webhooks or onboarding returns (they are under `/api`), and none for Apple Pay on the web: Stripe registers the payment method domain through its API (`docs/design/payments-stripe.md` section 8). The existing dotfile rule already lets `/.well-known/` through if Stripe ever asks for a file.

Back up the vhost, edit, `nginx -t`, reload. Rydit's vhosts are not touched.

## 6. Cron

One line, installed by the deploy script on production only (staging gets none):

```
* * * * * cd /var/www/html/gocha && /usr/bin/php artisan schedule:run >> /var/www/html/gocha/storage/logs/scheduler.log 2>&1
```

Phase 3 entries in `app/Console/Kernel.php` (times in UTC, `config/app.php`):

| Command | When | What | Without it |
|---|---|---|---|
| `gocha:orders-expire` | every minute | Expires unpaid orders past the window (gives back stock and slots), cancels reservation requests still unanswered at their start time; with payments on, sweeps and resends unanswered refunds | **Needed even with payments off**: unpaid orders would hold stock for ever |
| `gocha:payments-events-replay` | every 5 minutes | Replays failed or stuck Stripe events with backoff, cap 8 | Does nothing without a Stripe key |
| `gocha:payments-reconcile` | daily 03:20 | Ledger against Stripe, previous 3 UTC days | Does nothing without a Stripe key |
| `gocha:business-drafts-prune` | daily | Deletes AI drafts and menu uploads older than the retention | Uploads would stay past the promised 30 days |

Check on the server: `crontab -l | grep 'gocha && .*schedule:run'`, then `tail storage/logs/scheduler.log`.

## 7. Stripe webhook endpoints (only when payments go live)

**Owner, in the client's Stripe account, test mode first.** Both endpoints use the API version pinned in `config/payments.php` (`2026-11-18.endive`). Event lists: `docs/ops/payments-go-live.md` step 3.

| Endpoint | Stripe "listen to" | Secret |
|---|---|---|
| `https://app.gocha.ai/api/webhooks/stripe/connect` | Connected accounts | `STRIPE_WEBHOOK_SECRET_CONNECT` |
| `https://app.gocha.ai/api/webhooks/stripe/platform` | Your account | `STRIPE_WEBHOOK_SECRET_PLATFORM` |

- No session and no CSRF: the signature over the raw body is the credential. Outside the shared `api` limit (`throttle:stripe-webhook`, 6000/min per IP).
- They answer even with payments off, so a payment taken before a switch-off still settles.
- Without a configured secret every delivery answers 400 `WEBHOOK_SIGNATURE_INVALID` (expected until go-live).
- Onboarding returns `GET /api/payments/onboarding/{id}/refresh|return` are signed links: nothing to configure in Stripe beyond the Connect settings (`docs/design/payments-stripe.md` section 12).

Turning payments on is a separate step after this release: `docs/ops/payments-go-live.md` (test mode on a non-production environment, the eight checks of design 15.3, then live with one real business). Stripe's approval of the platform and of each business is Stripe's, not ours.

## 8. Server packages

- PHP `gd` with JPEG, PNG and WebP: business photos, catalog photos and menu photos are re-encoded with GD. `inspect.sh` lists `gd`; WebP support is not checked on the server yet.
- PHP `curl` (already used): Stripe SDK `stripe/stripe-php ^23.1` and the website reader (cURL pinned to the checked address). `composer install --no-dev` in the deploy brings the SDK.
- Optional `poppler-utils` for `GOCHA_PDFINFO_PATH`.
- `ffmpeg` is a 1A/2 item (voice), not Phase 3.

## 9. Web admin: first admin

**Owner, after the deploy and the nginx rule** (`docs/ops/admin.md` sections 3 to 5):

1. The person needs a Gocha user with that email (sign in once, or `php artisan gocha:provision-user <email>`).
2. `sudo -u www-data php artisan gocha:admin-create <email>` (asks for the password at a hidden prompt; never on the command line). `--role=support` for support staff.
3. First sign-in at `https://app.gocha.ai/admin/login`: authenticator setup and 8 recovery codes.
4. Check the audit triggers: `SELECT trigger_name FROM information_schema.triggers WHERE event_object_table='admin_audit_log';` → `admin_audit_log_no_update`, `admin_audit_log_no_delete`.
5. **(3-17)** In a browser: Businesses, Verifications (open one document), Reports, Users (look yourself up), Orders, Fees, Payouts, Admins; then find the rows in `/admin/audit`.

`gocha:admin <email>` still sets the API flag for the in-app Admin review screen; it does not open `/admin`. **(3-17)** The review login account cannot be disabled from the admin, on purpose.

## 10. Smoke checks after the deploy

The README "Smoke checks" list plus its new "Phase 3: business, orders, payments, admin" section. Minimum:

- `GET /api/health` → 200 `status: ok`; `GET /api/version` → `origin/main` HEAD; `GET /` → 200 HTML; `GET /api/meta` → 200 with `payments.enabled: false` and `businessAi: {extraction: false, websiteReader: false}` (until the owner switches them on).
- `GET /api/businesses` → 200 `{listings, paging, categories}`.
- `GET /api/orders` and `GET /api/businesses/mine/1/orders` without a session → 401 `UNAUTHENTICATED`.
- `POST /api/webhooks/stripe/connect` with an empty JSON body and no signature → 400 `WEBHOOK_SIGNATURE_INVALID` (not 404, 419 or 500).
- `GET /api/payments/onboarding/1/return` unsigned → 403 `FORBIDDEN`.
- After the nginx rule: `curl -sI https://app.gocha.ai/admin` → 302 to `/admin/login`.
- Signed in on the web app with a test account: Discover → Businesses lists approved businesses; a business page opens.

## 11. Store release

**Owner** (builds, consoles and submission):

1. Version bump in all the places of `PROJECT_KNOWLEDGE.md` section 5 (`package.json`, `store/version.json`, `build.gradle`, the Xcode project in two places each). Not done in this task.
2. Update `ios/GochaApp/PrivacyInfo.xcprivacy` in the same build: add Phone Number, Physical Address and Purchase History (all linked, App Functionality, not tracking), as listed in `store/privacy/app-privacy-details.md` → "Phase 3". Not done here (docs only).
3. App Store Connect → App Privacy: `store/privacy/app-privacy-details.md` → "Phase 3".
4. Play Console → Data safety: `store/privacy/data-safety-questionnaire.md` → "Phase 3". Also re-check Play Console → App content → Financial features (section "Phase 3" of that file).
5. The privacy policy at https://gocha.ai/privacy and the terms at https://gocha.ai/terms (separate host, not in this repo): updated by the client's lawyer from `store/privacy/policy-and-terms-phase-3.md` **before** submission.
6. Demo business for review in production, set up as `store/apple-app-store/REVIEW_NOTES.md` → "Phase 3" says (owner decision on its visibility in Discover).
7. Review notes: the same file. Google Play: paste the same steps into App content → App access.
8. What's new: `store/release-notes/phase-3.md` (8 languages).
9. Screenshots: unchanged unless the owner wants business screens; the capture script must not show payments while they are off (`store/README.md`).
10. Builds: `npm run android:bundle`; Xcode archive. No simulators on our side: real-device checks are the owner's.

Apple and Google decide the reviews and their timing; nothing here guarantees approval.

## 12. Switching things off after release

| Problem | Do |
|---|---|
| Payments misbehave | `GOCHA_PAYMENTS_ENABLED=false`, `config:cache`. Refunds and webhooks keep running; do not remove the Stripe keys while any paid order is open |
| Automatic refunds misbehave | `GOCHA_PAYMENTS_REFUNDS_PAUSED=true` |
| AI drafts or the website reader misbehave | `GOCHA_BUSINESS_EXTRACTION_ENABLED=false` / `GOCHA_WEBSITE_READER_ENABLED=false` |
| A business must disappear | Admin → Businesses → Suspend with a reason (3-17). Open orders stay with the owner to finish |
| A user must be locked out | Admin → Users → Disable with a reason (3-17, admin role). Tokens are revoked at once. The review account cannot be disabled, on purpose |
| The admin must go dark | `ADMIN_PANEL_ENABLED=false` |

## 13. Owner-only items, in one list

- Merging `phase/3` into `main`, the production deploy and the staging rehearsal (sections 1, 2).
- Production database backup; any migration rollback.
- Server `.env` changes and `config:cache`; the Stripe secrets in Infisical and the server `.env`.
- `provision-runtime.sh` (workers, cron check, PHP limits) and `queue-ping` before any queued feature is switched on.
- The two nginx rules (`/admin`, `/storage/`).
- First web admin and its 2FA; the audit trigger check.
- Stripe: account, Connect settings, test mode, webhook endpoints, live keys, turning payments on (`docs/ops/payments-go-live.md`).
- Turning on the website reader or AI extraction (and the blocked IP list first).
- Version bump, `PrivacyInfo.xcprivacy`, builds, store forms, privacy policy and terms on gocha.ai, demo business, submission.
- The decisions in `store/privacy/policy-and-terms-phase-3.md` section 5 (Q9, Q12, Q13, merchant terms, refunds, retention).
