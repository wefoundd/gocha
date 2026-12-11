# Gocha: project knowledge for AI agents

Read this before changing code. It describes how the project is built today, the conventions to follow, and the traps that cause regressions.

Snapshot: 2026-12-10, integration branch `phase/1a` (Phase 1A tasks merged, not yet released or deployed). The shipped store build is v1.0.1 (iOS build 1, Android versionCode 4). If code and this file disagree, trust the code, then update this file.

**Built but not live.** Phase 1A code is on `phase/1a`, not on `main` and not on the production server. Even after it ships, three parts stay dark until an operator acts: realtime needs the 1A-02 server runtime (queue worker, Reverb, `/ws/` proxy; section 4), push needs the Firebase project, the APNs key and the 1A-10 client, and existing media files need the `gocha:media-make-private` run (`docs/ops/private-media.md`). Section 4 "Phase 1A rollout state" has the full list.

Also read: [AGENTS.md](AGENTS.md) and the rules in `.cursor/rules/*.mdc` (summarized in section 9).

## 1. What Gocha is

A messaging super-app: chats, groups, broadcasts, statuses, AI Catch Up summaries, profile cards and business listings. One React Native codebase ships to iOS (App Store), Android (Google Play) and web (https://app.gocha.ai). A Laravel JSON API backs all three.

Planned next: in-chat commerce (orders, bookings, payments), a full AI assistant, calls, and interactive group posts.

| Part | Path | Stack |
|---|---|---|
| API | `app_gocha/` | Laravel 10, PHP 8.3 (composer `^8.1`), Sanctum 3, MySQL/MariaDB in prod |
| App (iOS/Android/web) | `mobile/gocha-app/` | React Native 0.87, React 19, React Navigation 7, Vite 5 + react-native-web for web, TypeScript |
| Deploy scripts | `scripts/`, `deploy/nginx/` | rsync to a Contabo VPS (shared with Rydit), nginx, php8.3-fpm |
| Store kit | `mobile/gocha-app/store/`, `fastlane/` | |

- Identity: bundle ID / applicationId `com.gochaapp`. The iOS target is iPhone only (`TARGETED_DEVICE_FAMILY = 1`).
- Git: `origin` = github.com/wefoundd/gocha, default branch `main`.
- **Phase branches.** Every merge into `main` auto-deploys the web app to production, so each phase has an integration branch (`phase/1a` now). Task branches start from it and their PRs target it (`--base phase/1a`), never `main`. It merges into `main` only at release (`docs/PLAN.md` 7.2).
- Branch names: `feature/`, `fix/`, `chore/`, `docs/`, `audit/`, or `cursor/<slug>`.
- Commit messages: imperative, sentence case, ending with a period.
- Rydit (rides) is our own separate project on the same server. Local repos: `~/Desktop/workspace/laravel/rydit-admin` (API, routes in `routes/*.php`, rider endpoints such as `get-quote` and `create_booking`, which use a bid model) and `~/Desktop/workspace/react-native-testing/rydit-regular`. No Gocha↔Rydit integration code exists yet.

## 2. Backend (`app_gocha/`)

### Layout and conventions
- **Controllers** live in `app/Http/Controllers/Api/*Controller.php`; API admin controllers are in `Api/Admin/`. The web admin (3-16) is separate: `app/Http/Controllers/Admin/`, `app/Admin/`, `routes/admin.php`, `resources/views/admin/` (see "Web admin" below). Controllers are fat: `ConversationController` is about 800 lines.
- **Validation** is inline with `$request->validate()`. There is no `app/Http/Requests` and no `app/Http/Resources`.
- **Payloads** are built by model methods (`toPayload`, `toAuthPayload`, `toSummaryPayload`, `toPublicPayload`, `toOwnerPayload`) or by private `toXPayload` methods in controllers.
- **Enum-like constants** are final classes with string constants and `all()` in `app/Support/` (not PHP enums). Examples: `MessageType`, `ConversationType`, `AppLanguage`, `BusinessListingStatus`, `GroupPrivacy`, `StatusType`, `VerificationStatus`, the `ProfileCard*` classes, `CorrelationId`.
- **Services** live in `app/Services/<Area>/XService.php`. Areas: Ai, Alerts, Auth, Business, CatchUp, Chat, GochaAi, Groups, Locale, Mail, Media, Places, Profile, Push, Safety, Status, Verification, WebsiteReader (3-04), and Calls (1B-02). Queued jobs are in `app/Jobs` (`Business/ReadBusinessWebsite`, `Business/ImportBusinessPhoto`, `Push/SendMessagePushes`, `Calls/ExpireCallRing`, `Calls/EndDroppedParticipant`, `Chat/TranscribeVoiceMessage`, `Chat/TranslateVoiceTranscript`, `Chat/PurgeSenderTranscripts`, `QueuePing`); broadcast events in `app/Events/Chat` and `app/Events/Calls`.
- **Config:**
  - `config/gocha.php`: realtime (public socket address), auth/OTP limits and `auth.device_tokens` (rotation), moderation, review_login, firebase, push, calls (kill switch, provider, LiveKit keys, timeouts, `e2ee` for end-to-end media encryption, off), resend, google_places, openai (model, hourly budget), transcription (2-08: kill switch, model, own budget, daily cap), private_media, chat_media (upload limits), voice (transcoding), gocha_ai, catch_up, website_reader (3-04: limits, user agent, rate limits, kill switch), business_photos (3-07: count, upload and download caps, pixel and edge limits, import limits, rights statement version), alerts, ai style rules.
  - `config/reverb.php` and `config/broadcasting.php` (`reverb` connection): realtime. `BROADCAST_DRIVER=log` is forced to `null` outside `local` and `testing`, because it would write message text to the log.
  - `config/business.php`: the industry list, validated with `Rule::in`.
  - `config/orders.php` (3-10): payment window, creation limits, reservation capacity and the Q12 payment mode.
  - `config/catalog.php` (3-09): accepted catalog currencies with their minor-unit decimals, and catalog limits.
- **Policies** (3-09): `app/Policies/BusinessListingPolicy.php` (`manageCatalog`, and `managePhotos` since 3-07, owner only), registered in `AuthServiceProvider`; the first Laravel policy. Older endpoints still check ownership in the controller (`authorizeOwner`). Since 3-10 also `placeOrder` / `manageOrders` on it, plus `OrderPolicy` and `ReservationPolicy` (the customer's side).
- **Exceptions:** `app/Exceptions/Handler.php` plus the domain exceptions `OrderException` (3-10), `GroupPostException`, `CallException`, `OtpRequestException` and `OtpVerificationException`.

### JSON conventions
- **Response keys are camelCase** (`unreadCount`, `otherUserId`).
- **Request fields are mostly camelCase**, but some business fields are snake_case (`google_place_id`, `no_physical_address`). Check each endpoint.
- **Success responses** wrap the result under a resource key: `{message:{...}}` (201), `{conversations:[...]}`, `{ok:true}`. There is no global envelope.
- **Errors** have the shape `{code, message, correlationId, retryable, timestamp}`, plus `errors{}` on 422 and `retryAfterSeconds` on 429.
  - Codes: `UNAUTHENTICATED` 401, `FORBIDDEN` 403, `NOT_FOUND` 404, `CONFLICT` 409, `CSRF_MISMATCH` 419, `VALIDATION_ERROR` 422, `RATE_LIMITED` 429, `INTERNAL`.
  - The Handler **replaces the message text of generic HttpExceptions**. For a custom message, throw a domain exception or return `response()->json(['code'=>..,'message'=>..], status)`.
  - The 429 wording always mentions sign-in attempts.
  - A `ModelNotFoundException` (route-model-binding miss, `firstOrFail`) answers 404 `NOT_FOUND` ("That item could not be found.") since 3-09; before that it fell through to 500 `INTERNAL`.
  - `BusinessChatException` (3-02) and `BusinessPhotoException` (3-07) render `{code, message, ...extra}` with their own status (403, 404, 409, 422, 429 or 503; 429 is `retryable`).

### Routes (`routes/api.php`, `/api` prefix; `web.php` is empty; `routes/admin.php` is the web admin under `/admin`)
The global `api` limiter allows 60 requests per minute per user or IP. Named limiters are defined in `app/Providers/RouteServiceProvider.php` (`api`, `media`, `otp-request`, `otp-verify`, `review-login`, `token-rotate`, `device-token-issue`, `calls-start`, `calls-signal`, `calls-read`, `calls-webhook`, `orders-create`, and for the web admin `admin-login`, `admin-2fa`) and `BroadcastServiceProvider` (`broadcasting-auth`, 120/min); others are inline `throttle:N,1`.

- **Public:**
  - `GET /health`, `GET /version` (reports `APP_BUILD_SHA`)
  - `GET /meta` (auth config, languages, the Firebase web config, whether review login is enabled, and `realtime: {key, host, port, scheme, path}` or `null`; see "Realtime" below)
  - `GET /groups/discover`, `GET /groups/search`
  - `GET /businesses` (3-01: approved only; `q` matches name, description, address and category label with `LIKE`, wildcards escaped; `category` must be an industry id from `config/business.php`; `page` and `limit` (default 20, max 50); returns `{listings, paging:{page,limit,hasMore,nextPage}, categories:[{id,label,count}]}`, the categories in use), `GET /businesses/industries`, `GET /businesses/{slug}` (404 when not approved; since 3-07 `listing.photos[]` = ready gallery photos `{id, url, width, height, isCover}` in the owner's order, and `coverPhotoUrl` prefers the gallery cover), `GET /businesses/{slug or id}/catalog` (3-09: available items of an approved business, else 404)
  - `GET /c/{slug}` (public profile card)
- **Auth (outside sanctum):**
  - `POST /auth/otp/request`, `POST /auth/otp/verify`
  - `POST /auth/review/login`
  - `POST /auth/switch` (30/min). Needs a valid device token owned by the target account (1A-18); `{userId}` alone answers 403 `DEVICE_TOKEN_REQUIRED`. Kill switch `GOCHA_SWITCH_REQUIRES_DEVICE_TOKEN=false`.
  - `POST /auth/clear-session` (supported) and `GET /auth/clear-session` (kept for shipped builds; ignored for cross-site browser requests), `POST /auth/logout`
- **`POST /broadcasting/auth`** (registered in `BroadcastServiceProvider`, not `api.php`; `auth:sanctum`): channel auth for the realtime socket.
- **`auth:sanctum` group:**
  - **Me and profile** (`ProfileController`):
    - `GET /me`
    - `GET|PUT /me/settings` (`AccountSettingsController`, see "Account settings" below)
    - `PUT|DELETE /me/push-token` (`PushTokenController`, PUT 10/min, see "Push" below)
    - `POST /profile/{accept-terms,ai-consent,onboarding,update,contact,mode,language,username,avatar}`
    - `GET /users/search`
  - **Accounts:** `GET /accounts/linked`, `POST /accounts/link`, `POST /accounts/unlink`, `POST /auth/device-token` (20/min per user), `POST /auth/token/rotate` (12/min per token, see "Device tokens" below), `POST /account/delete` (5/min)
  - **Safety:** `GET|POST /blocks`, `DELETE /blocks/{user}`, `POST /reports` (20/min)
  - **Search and places:** `GET /search`, `GET /places/autocomplete`, `POST /places/details`
  - **Chat** (`ConversationController`):
    - `GET|POST /conversations` (GET takes optional `limit`/`cursor`), `GET /inbox/unread`, `GET /conversations/{c}`
    - `GET|POST /{c}/messages` (GET takes optional `limit`/`before`/`after`), `POST /{c}/messages/{m}/act`, `POST /{c}/messages/{m}/delete`
    - `GET|POST /{c}/typing` (POST is 120/min), `POST /{c}/read`
    - `POST /{c}/participants`, `DELETE /{c}/participants/{user}`
    - `PUT /{c}/preferences` (`ConversationPreferenceController`): the caller's own `muted`, `mutedUntil`, `hidden`, `locked`. Idempotent; refuses any PIN field.
    - `POST /businesses/{id}/conversation` (3-02, `startBusiness`, 30/min): opens or reuses the caller's business chat with the listing's owner (201 new, 200 reused). Rules in `BusinessChatService` (see "Other services").
  - **Statuses:**
    - `GET|POST /statuses`, `POST /statuses/media`
    - `GET /statuses/users/{user}`
    - `POST /statuses/{s}/view`, `GET /statuses/{s}/viewers`
    - `PATCH|POST|DELETE /statuses/{s}`
  - **AI:** `GET /catch-up`, `POST /gocha-ai/chat` (30/min)
  - **Profile cards:**
    - `/profile-cards` (CRUD, photo, request, grant)
    - `/profile-cards/requests`, `/profile-cards/accesses/{a}/approve|decline`
    - `GET /users/{user}/profile-cards`
  - **Groups:** `GET /groups/mine`, `POST /groups`, `PUT /groups/{g}`, `POST|GET /groups/{g}/join-requests`, `.../{membership}/approve|decline`
  - **Businesses (owner):**
    - `GET /businesses/mine`, `POST /businesses`, `POST /businesses/import-google`
    - `PUT /businesses/mine/{id}`, plus `.../draft|submit|unpublish|cover|logo|sync-reviews`
    - `DELETE /businesses/mine/{id}`
    - `POST /businesses/mine/{id}/chat` `{enabled}` (3-02): the owner turns "Customers can message" on or off, live listings included.
    - **Catalog** (3-09, `CatalogController`, `docs/design/catalog.md`): `GET|POST /businesses/mine/{id}/catalog`, `POST .../catalog/reorder`, `PUT|DELETE .../catalog/{item}`, `POST .../catalog/{item}/availability`, `POST|DELETE .../catalog/{item}/photo`. Owner only through `BusinessListingPolicy`; the item must belong to the business (404).
    - **Photos** (3-07, `BusinessPhotoController`, `docs/design/business-photos.md`): `GET|POST /businesses/mine/{id}/photos` (POST multipart `photo` + `rightsConfirmed`), `GET .../photos/website-candidates`, `POST .../photos/import {urls, rightsConfirmed}` (202, queued), `POST .../photos/reorder {ids}`, `POST .../photos/{photo}/cover`, `DELETE .../photos/{photo}`. Owner only through `BusinessListingPolicy::managePhotos` (admins refused); a photo of another listing is 404. Changes use the `business-photos` limiter (30/min per user); imports also have hourly limits per business, user and service in the service.
    - **Website reader** (3-04, `BusinessWebsiteReadController`, owner only): `POST /businesses/mine/{id}/website-read` (optional `url`; 202 queued, 200 if one is in progress, 422 unsafe URL, 429, 503 when off), `GET .../website-read/{readId}` (poll; `result` only when `done`), `GET .../website-read` (latest or `null`). Limits are counted in the service after the owner check (3 per business, 6 per user, 30 overall, per hour; atomic, a refused start uses nothing). The in-progress check, limits and start run under `Cache::lock("website-read:business:{id}")`; a start that finds it taken gets the in-progress answer (200, `websiteRead` may be `null`).
    - **Orders and reservations, business side** (3-10, `docs/design/orders.md`): `GET /businesses/mine/{id}/orders|reservations`, `GET .../{order|reservation}`, `POST .../{order|reservation}/transition` (`{to, refund?, reason?}`). Owner only (`BusinessListingPolicy::manageOrders`).
  - **Orders and reservations, customer side** (3-10, `OrderController`, `ReservationController`): `POST /businesses/{id}/orders|reservations` (`throttle:orders-create`, needs `idempotencyKey`), `GET /orders`, `GET /orders/{id}`, `POST /orders/{id}/submit|cancel`, `GET /reservations`, `GET /reservations/{id}`, `POST /reservations/{id}/cancel`. **No route marks an order paid, refunded or expired.**
  - **Verification:** `GET /verifications/mine`, `POST /verifications/user`, `POST /verifications/business/{id}`. Documents go to the private disk; `documentUrl` is `null` in these owner responses. Business documents (3-03): a photo (jpg, png, webp, heic) or a PDF, up to 10 MB, checked by content; owner only; one at a time (409 `VERIFICATION_PENDING` while one waits, 409 `ALREADY_VERIFIED` once verified); a rejection allows a new upload. Submitting sets the listing's `verification_status` to `pending`.
  - **Admin API** (`prefix admin`, middleware `admin` = `EnsureAdmin`, which checks `users.is_admin` and otherwise returns 403 `FORBIDDEN`; used by the app's `AdminReviewScreen`, not by the web admin):
    - `GET /admin/reports`, `POST /admin/reports/{r}/resolve`
    - `GET /admin/business-listings`, `POST .../{id}/approve|reject`
    - `GET /admin/verifications`, `POST .../{id}/approve|reject`. Only these admin responses carry `documentUrl`, a signed link to the private document.
  - **Private media** (1A-16, `MediaController`, no auth header, middleware `signed:relative` + `throttle:media`, outside the `api` limit): `GET /api/media/{path}` for chat media and offer images, `GET /api/media/verification/{id}` for verification documents. A bad, changed or expired signature answers 403.
- **Calls** (1B-02, `CallController`, middleware `calls.enabled` then `auth:sanctum`, outside the `api` limit, own limiters): `POST /conversations/{c}/calls`, `GET /conversations/{c}/calls/active`, `GET /calls`, `GET /calls/{call}`, `POST /calls/{call}/accept|decline|cancel|leave|token`. `POST /calls/webhook/{provider}` (`CallWebhookController`) has no session; the provider's signature is the credential. While `GOCHA_CALLS_ENABLED=false` (the default) all answer `404 CALLS_DISABLED` except leave and the webhook, which stay open so a live call can always end. See "Calls, server side" below.

Route model binding is not scoped. Controllers must check membership and ownership themselves (`authorizeParticipant`, `authorizeOwner`, and that the message belongs to the conversation). Do the same in every new endpoint.

### Data model (`database/migrations`, dated 2026-08 to 2026-12; only `UserFactory` exists)
- **`users`:**
  - Columns: email (nullable), phone, username, language, avatar_path, profile_mode, business_chat_name, active_business_listing_id, primary_login_channel, user_verification_status.
  - Flags: `is_admin`, `discoverable`, `ai_features_enabled`, `ai_consent_decided_at`, `terms_accepted_at`, and (1A-11, default true) `read_receipts_enabled`, `notify_messages`, `notify_previews`, `notify_sound`.
  - `allowsAiProcessing()` is **the single AI consent gate**.
- **`conversations`:** type `dm|group|broadcast`, name, created_by_user_id, last_message_body/at/sender_user_id, `message_sequence` (the per-chat counter, 1A-05).
  - Business chats (3-02): `is_business` (bool) and `business_listing_id` (nullOnDelete) on a `dm`; the customer is `created_by_user_id`, unique per (listing, customer). They are kept apart from personal DMs: `Conversation::personal()` is used by direct-chat lookup, broadcasts, status contacts and contact search, so a customer never becomes a status contact. `displayNameFor` shows the business name to the customer and the customer's name to the owner.
  - Its participants are in `conversation_participants` (`unread_count`, `last_read_at`, and the caller's own chat flags `is_muted`, `muted_until`, `is_hidden`, `is_locked` from 1A-09).
- **`messages`:**
  - Columns: type, body, `metadata` (json), `delivered_at`, `read_at`, `deleted_at`, `sequence` (nullable; unique per conversation, see "Realtime").
  - `deleted_at` is set by hand; the model does not use SoftDeletes.
  - Related tables: `message_hides` (delete for me) and `message_responses` (`message_id`, `user_id`, `choice`; unique).
- **Groups:** `community_groups` (owner, linked conversation, `show_in_around_me`, place fields) and `community_group_memberships` (status pending/approved, role).
- **Businesses and verification:**
  - `business_listings`: owner/submitter/reviewer, slug, category, address, website, cover/logo paths, `google_place_id`, `google_reviews` (json, no longer written; nulled by migration and kept only for rollback), status `draft|pending_review|approved|rejected|unpublished`, `verification_status`, `chat_enabled`.
  - `verification_submissions`: ID documents.
  - **Catalog** (3-09, `docs/design/catalog.md`): `catalog_items` (business, type `product|service`, name, description, `price_minor` integer minor units, `currency` ISO 4217, `photo_path` on the public disk, `is_available`, `stock` NULL = unlimited, `duration_minutes` for services, `sort_order`, soft deletes), `catalog_option_groups` (name, `is_required`, `selection` `single|multi`) and `catalog_option_values` (name, `price_delta_minor`). One currency per business. Stock is decremented only by orders (3-10), under a row lock.
- **Orders and reservations** (3-10, `docs/design/orders.md`): `orders` (`kind` `order|reservation`, business, customer, `conversation_id`, `status`, fulfilment type and address, `currency`, `total_minor`, `fee_bps` / `fee_minor` NULL until 3-14, `payment_intent_id` unique, idempotency key unique per customer, `expires_at`, paid / refund / cancel timestamps), `order_lines` (a copy of the item: name, unit price, chosen options with deltas, quantity, line total), `reservations` (service copy, `starts_at`, `ends_at`, `party_size`, `status`, `payment_mode`, `order_id` for a paid one) and `commerce_transitions` (audit trail: actor, user, from, to, reason, when). Links to business, customer and item become NULL on delete.
  - **Payments** (3-13, `docs/design/payments-stripe.md`; read it before building 3-14 or 3-15). **Design only, nothing built**: no Stripe package, table, route or key exists yet. Direct charges on full-dashboard connected accounts (Stripe collects its fees from the business and carries losses), fee in basis points copied onto the order, only a verified webhook marks an order paid or refunded, ledger reconciled daily.
- **Status:** `status_items` (expires_at) and `status_views`.
- **AI:** `catch_up_briefs` (summary, attention, plans, priority, source_message_id) and `pipeline_heartbeats`.
- **Transcripts** (2-08): `message_transcripts` (message_id unique, cascade; status `pending|processing|done|failed|unavailable`; `text` and `translations` encrypted, `longText`; `language`; `reason` code).
- **Business photos** (3-07): `business_photos` (business_listing_id cascade, status `pending|importing|ready|failed`, `reason` code, source `upload|website`, `source_url` (untrusted), `path` on the public disk under `business-photos/{listing}/`, width, height, bytes, `is_cover`, `sort_order`, `rights_confirmed_by_user_id`, `rights_confirmed_at`, `rights_statement`). The model refuses to create a row without the rights fields.
- **Website reads** (3-04): `business_website_reads` (business_listing_id cascade, requested_by_user_id, url, final_url, status `queued|running|done|failed`, `reason` code, robots_policy, pages_fetched, `result` JSON longText, started_at, finished_at). The newest 5 per business are kept.
- **Profile cards:** `profile_cards` and `profile_card_accesses`.
- **Auth and safety:** `login_otps`, `personal_access_tokens` (plus `rotated_from_id`, `rotated_via`, `rotated_at` from 1A-17), `account_links`, `user_blocks`, `content_reports`.
- **Push:** `device_push_tokens`, one row per (device id, account), tied to the Sanctum token that registered it (1A-08).
- **Web admin** (3-16): `admin_accounts` (user_id unique with cascade, email, role `admin|support`, password hash, `totp_secret` with the `encrypted` cast, totp_confirmed_at, totp_last_step, recovery_codes as hashes, failed_attempts, locked_until, auth_version, disabled_at) and `admin_audit_log` (admin_account_id, actor_email, actor_role, action, target_type, target_id, before, after, ip, user_agent, correlation_id, created_at; no foreign keys, no updates, triggers refuse UPDATE and DELETE).
- **Calls** (1B-02): `calls` (conversation, initiator, kind `audio|video`, state, end_reason, room_name, started/answered/ended_at) and `call_participants` (state, reason, accepted_device, joined/left_at, provider_session_id and provider_left_at for the reconnect grace). Since 1B-07 `calls.e2ee` (fixed at creation) and `calls.e2ee_key` (the media key, `encrypted` cast, hidden, NULL once the call is over). Two nullable unique columns enforce the rules in the database: `calls.active_conversation_id` (one live call per conversation) and `call_participants.active_user_id` (one call per user at a time).

### Web admin (3-16, `docs/design/admin.md`, runbook `docs/ops/admin.md`)
Server-rendered staff admin at `/admin` on the same Laravel app: plain Blade and controllers, no new packages, no JavaScript, no asset files. Filament was tried and removed (design doc section 1). 3-17 adds the pages on this base.
- **Routes** (`routes/admin.php`, group `admin.web`, name prefix `admin.`): `GET|POST /admin/login`, `GET|POST /admin/two-factor`, `POST /admin/two-factor/setup`, then inside the `admin.panel` group `GET /admin` (dashboard), `POST /admin/logout`, `GET /admin/account`, `POST /admin/account/password`, `POST /admin/account/recovery-codes`, `GET /admin/audit`.
- **Sign-in:** email + password (`admin_accounts.password`, never `users.password`), then a TOTP code (`App\Admin\Totp`, RFC 6238). Every refused password costs one `Hash::check` (unknown, disabled and locked emails check the constant `AdminAuthService::DUMMY_HASH`, bcrypt cost 12 = the `BCRYPT_ROUNDS` default; replace it if that changes). The authenticator is set up at the first sign-in: the key is kept only in the pending session (encrypted, a new one per pending session) and written to the account only when a code from it is confirmed. 8 recovery codes are stored hashed and work once. 5 wrong passwords or codes lock the account for 15 minutes; every secret check runs in `AdminAuthService::attempt()` under a row lock on the account (lock state, check and failure count in one step; `AdminLockoutConcurrencyTest` proves it with parallel processes on MySQL/MariaDB). Limiters `admin-login` (IP, email) and `admin-2fa` (IP and pending account) on top. On the account page the current password / code re-checks are limited (`admin-reauth`, 5 a minute) and the session is signed out after 3 wrong entries (`admin.reauth`). Rules are in `App\Admin\AdminAuthService`.
- **Session:** a second session store (`App\Admin\AdminSessionManager`, middleware `StartAdminSession`) with its own cookie `gocha_admin_session`: path `/admin`, Secure, HttpOnly, SameSite=Strict, ends with the browser. Idle timeout 15 minutes, 8 hours at most. With the file driver its files are in `storage/framework/admin-sessions`, never the app's session folder (session clean-up there would delete app sessions older than 8 hours). Guard `admin` (driver `admin-session`, provider `admin_accounts`). `config/session.php`, the `web` guard and Sanctum are untouched. During an admin request the container's `session` / `session.store` are the admin ones (so `@csrf`, `back()`, `old()` work) and are restored afterwards.
- **Middleware:** group `admin.web` = `AdminBoundary` (off switch `ADMIN_PANEL_ENABLED`, CSP without scripts, no-store, no framing), cookies, `StartAdminSession`, `VerifyAdminCsrfToken` (no exceptions, no `XSRF-TOKEN` cookie, enforced in tests). Group `admin.panel` = `AuthenticateAdmin` (active account, timeouts), `EnsureAdminTwoFactor` (session mark for this account and its `auth_version`), `AuditAdminMutations`. Alias `admin.can:<permission>` = `EnsureAdminPermission`.
- **Roles:** `admin` and `support`; the map is `App\Admin\AdminPermission` (support: reports and users only; fees, businesses, verifications and documents, orders, payouts and the audit log are admin only). Every panel route must name a known permission (a test enforces it).
- **Audit:** `App\Admin\AdminAudit::record()` writes `admin_audit_log`; secrets are stripped from `before`/`after` by whole words of the key (`AdminAudit::isSecretKey`: `new_password`, `totpSecret`, `X-Api-Key`, `recovery_codes` yes; `passport`, `currency_code`, `codes_left` no). `AuditAdminMutations` writes a fallback row for any changing request that wrote none. The table is append-only twice: `AdminAuditLog` throws on update/delete, and database triggers refuse `UPDATE`/`DELETE` (SQLite and MySQL/MariaDB; if the trigger cannot be created the migration logs a warning and the audit page shows it).
- **Relation to `users.is_admin`:** none in code. `EnsureAdmin` still guards `/api/admin/*`. A web admin sign-in does not set `is_admin`, and `is_admin` does not open `/admin`. `gocha:admin --revoke` also disables that person's web admin sign-in when its role is `admin`.
- **Adding a page:** design doc section 7 (route with `admin.can`, controller extending `AdminController`, view extending `admin.layout`, audit row in the same transaction, test with `Tests\Support\ActsAsAdmin`).

### Message system
- **Types** (`MessageType`): `text`, `emoji`, `image`, `voice`, `file`, `offer`, `poll`, `rsvp`, `ride`, and `call` (a call-log entry only the server writes; payload adds `call{}` and a plain `text` label). The interactive ones are offer, poll, rsvp and ride, and they are **group only** (`GROUP_ONLY` error in a DM).
- **Sending** (`sendMessage`):
  - Interactive types go to `GroupPostService::create`.
  - Images go to `ChatMediaMessageService` (`metadata.mediaPath` on the private disk).
  - Voice notes and files (`type=voice|file`, multipart field `file`) go to `storeAttachmentMessage`, then `ChatMediaMessageService::createVoice` / `createFile`.
    - `ChatUploadInspector` decides the real type from the file's first bytes. The client's MIME type and extension are never trusted, and the stored extension is chosen by the server. A refused file answers 422 `UNSUPPORTED_FILE_TYPE`.
    - Limits (`config/gocha.php` `chat_media`): voice 10 MB and 30 minutes, file 20 MB. Files: pdf, doc(x), xls(x), ppt(x), txt, zip, rar, jpg, png, gif, webp, mp4, m4v, mov, webm.
    - Voice needs `durationSec`. Metadata holds `mediaPath`, `fileName`, `mimeType`, `fileSize`, and `durationSec` for voice.
    - `VoiceTranscoder` converts browser recordings (WebM/Ogg Opus) to AAC `.m4a` with `ffmpeg`, because iPhones cannot play WebM. Without `ffmpeg` the original is kept (plays on Android and web only). Settings: `GOCHA_FFMPEG_PATH`, `GOCHA_VOICE_TRANSCODE`.
  - **All chat media paths and URLs go through `ChatMediaStorage`** (disk, folder, `url()`), including group-post offer images (`conversation-posts/`). Change it there, not in callers.
  - **Private media (1A-16):** chat media, offer images and verification documents are on the `private` disk (`storage/app/private`, outside the web root). `App\Services\Media\PrivateMedia` owns the disk, the signed URLs and the read fallback to the old `public` disk for files the migration has not copied yet. `mediaUrl` / `imageUrl` / admin `documentUrl` are signed URLs valid 6 to 7 hours (`gocha.private_media.url_ttl_minutes`, expiry rounded up to the hour so a refetch within the hour returns the same URL). Files download as attachments, images and voice play inline, Range requests work. Existing files: `php artisan gocha:media-make-private`, runbook `docs/ops/private-media.md`.
  - Text for a message with no body (chat list preview, Catch Up, broadcast copies) comes from `Support/MessagePreview` ("Photo", "Voice message", the file name). Interactive posts use `MessagePreview::post($type, $text)` ("Offer: ...", "Poll: ...", "RSVP: ...", "Ride: Woodmere → JFK"; label only when the text is empty), shared by the sender row, the member row in `ConversationController` (2-07: members used to see only the bare title), push and the delete paths. A ride preview never carries the date, time or seats (`GroupPostPreviewTest`, `MessagePushTest`). Previews stay English, as every other server preview.
  - Text and emoji are limited to 4000 characters.
  - One transaction updates the conversation's last message and bumps the other participants' `unread_count`. Blocked users and broadcasts are skipped.
  - Broadcast sends are owner only, and `BroadcastDeliveryService` copies each message into every recipient's DM.
- **Interactive actions:**
  - `POST .../act` accepts `claim|unclaim|taken|release|vote|close|join|leave`.
  - Every change must go through `GroupPostService::act`, which takes a row lock and runs `syncOfferStatus`.
  - Offer status (`available|taken`) and quantity live in `metadata.offer`.
  - Polls support `vote|multi` and an anonymous option. RSVP choices are `going|maybe|cant`.
  - **Ride (2-06, community ride, no payment):** create with `origin`, `destination` (required, max 120), `date` (`Y-m-d`, not before yesterday), `time` (`H:i`), `seats` (1 to `GroupPostService::RIDE_MAX_SEATS` = 8, the poster not counted). Stored in `metadata.ride`; body `origin → destination`; chat list / push preview "Ride: ...". Riders are `message_responses` rows with choice `rider`. `join` ("I'm in") counts riders under the row lock, so seats never oversell (409 `RIDE_FULL`); a rider's repeat join is a no-op; the poster cannot join (422 `OWN_RIDE`). `leave` when not on it is 409 `NOT_JOINED`. `close` is poster only; a closed ride refuses join, leave and a second close (409 `CLOSED`). `post.ride` carries seats, seatsTaken, seatsLeft, full, closed, riders, myJoined, canJoin, canLeave, canClose. Card: `RideCardPresenter`. Tests: `RidePostTest`. Composer: 2-07 (`GroupPostComposer` "Ride").
  - The payload exposes `message.post` with viewer flags (`canClaim`, `canClose`, `canUnclaim`). These fields are pinned for shipped builds (`StructuredCardTest`).
  - **Structured card (2-02, `docs/design/structured-card.md`):** offer, poll, rsvp and ride messages also carry `message.card`, slots resolved per viewer (`media`, `title`, `body`, `rows`, `choices`, `primaryAction`/`secondaryAction` with `labelKey` + English `label`, `statusBadge`, `footnote`, `compact`, `version`). One presenter per type in `app/Services/Chat/Cards/`, registered in `StructuredCardFactory`, reading the same `post` flags. Additive; actions still go only through `act`.
  - **Stale taps (2-05):** `act` refuses `release` unless the offer is taken (409 `NOT_TAKEN`) and `taken` unless it is available (409 `ALREADY_TAKEN`). An offer saved without `status` counts as taken when claims >= quantity. `vote` takes an optional `selected` (true/false = the intended state, a mismatch is a no-op); without it a vote toggles as shipped apps expect. Pinned in `GroupPostStaleTapTest`.
- **Message payload** (`toMessagePayload`): id (string), type, text, originalText, isTranslated, sourceLanguage, sentAt, senderUserId, senderName, isOutgoing, status (`sent|delivered|read`), post, card (interactive types only), plus mediaUrl, fileName and mimeType for image, voice and file. Voice and file add `fileSize` (bytes) and voice adds `durationSec` and `transcript` (2-08: `{status, text, originalText, isTranslated, language}` or null; text only for viewers allowed to see it). Built in `MessagePayloadFactory`.
- **Receipts:**
  - `delivered_at` is set when messages are fetched; `POST /read` sets `read_at` and resets unread to zero.
  - There are no per-reader receipts in groups.
  - Read receipts off (`users.read_receipts_enabled`, 1A-11): `POST /read` still clears the reader's unread count but leaves `read_at` empty and tells senders only `delivered`. That user also sees `delivered` instead of `read` on their own messages and gets no `read` receipt events. Messages read while it was off show as read the next time the chat is opened with it on.
- **Account settings** (`GET|PUT /api/me/settings`, `AccountSettingsController`, 1A-11): `{settings: {privacy: {readReceipts, discoverable}, notifications: {messages, previews, sound}}}`. PUT takes any part; unknown keys are refused. `discoverable` is the same column `POST /profile/update` writes. The notification preferences are stored on `users.notify_messages|notify_previews|notify_sound` (default on) and read with `User::notificationPreferences()`, which the push server side applies (no pushes are sent until push is switched on). The app loads them in `context/AccountSettingsContext.tsx` and caches a copy per account in `accountScopedKv`.
- **Push, server side** (1A-08, `docs/design/push.md`): `device_push_tokens` holds one row per (device, account); `PUT|DELETE /api/me/push-token` (`PushTokenController`) registers and removes, and sign-out, account deletion and unlink remove rows too (device id in `deviceId` or `X-Gocha-Device-Id`). New messages queue `SendMessagePushes` from `ChatRealtime::sendCreated`; `MessagePushService` applies the audience and content rules (sender, blocks, mute, hidden/locked, notification preferences) and sends through `PushSender` (FCM HTTP v1, `log` or `null`). Off by default (`GOCHA_PUSH_ENABLED=false`); FCM is only used in production on `app.gocha.ai`, never on staging, and never with a `sync` queue. **Built, not live:** the app does not register tokens yet (1A-10), the Firebase project and APNs key do not exist, and nothing has been sent to a real device. Turning it on: `docs/design/push.md` section 2.
- **Calls, server side** (1B-02, `docs/design/calls-backend.md`): signalling only; media goes through a call service behind `CallMediaProvider` (`LiveKitMediaProvider`, or `NullMediaProvider` by default), which mints 60-second join tokens, opens and deletes rooms, removes participants and verifies webhooks.
  - **Every state change goes through `CallService`**: one transaction, the call row locked, conditional updates. Do not update `calls.state` or `call_participants.state` anywhere else, or the race rules (double accept, accept vs cancel, decline vs accept, timeout vs accept) break.
  - Call `ringing → active → ended`, or `ringing → missed | declined | cancelled`. A 1:1 call ends when either side leaves, a group call when the last one leaves. Ring timeout 45 s (`ExpireCallRing` delayed job plus `gocha:calls-sweep` every minute). A callee already in a call is recorded missed (busy). A provider `participant_left` only counts for the user's current session id and after a 15 s reconnect grace (`EndDroppedParticipant` plus the sweep). The sweep also reconciles with LiveKit (lost webhooks, 1B-10): each `active` call answered 2+ min ago gets one `ListParticipants`; no room ends it `room_finished`, an accepted user missing from the room on two polls a minute apart leaves through the drop path (`leaveLocked`), an empty room whose users were all gone past the grace ends `room_finished`; a provider error changes nothing (`CallReconcileTest`). Group cap `max_group_participants` = 8. Calls switched off: the sweep closes every live call (`disabled`).
  - Blocks: refused both ways in a 1:1 chat (`USER_BLOCKED`), and a block made during a live 1:1 call ends it (`SafetyController::block`, guarded); in a group the blocked member is not rung and hears nothing.
  - Events `call.ringing|accepted|declined|cancelled|missed|ended|participant` go out after commit on `private-user.{id}` from `CallRealtime` (ids and states only, never a token or room name).
  - A finished call writes one `call` message in the chat (`CallLog`); it is not pushed as a message.
  - `CallPushService::ringing` is the seam for ringing pushes (1B-03/1B-04); today it only logs.
  - **End-to-end media encryption** (1B-07, `calls-backend.md` section 12), off by default (`GOCHA_CALLS_E2EE=false`; turning it on is the owner's decision after real-device tests).
    - On: each new call gets `e2ee = true` and a random 32-byte key, stored encrypted and set to NULL in `CallService::finish`.
    - **The key leaves the server only in `join.e2ee = {key, keyIndex: 0}`** (`CallService::joinToken`: start, accept, token, for an `accepted` participant of a live call). Never put it in the call payload, an event, a push, a log or the call-log message; `CallE2eeTest` checks each of those.
    - Capability header: an encrypted call refuses start, accept and token without `X-Gocha-Call-E2EE: 1` (`426 CALL_UPDATE_REQUIRED`), before any state change. An encrypted call without its key gives no token (`409 CALL_ENCRYPTION_UNAVAILABLE`).
    - Wording limit: the server holds the key during the call, so never claim "only the participants can read it".
  - **Built, not live:** off by default (`GOCHA_CALLS_ENABLED=false`), no LiveKit project, no ringing push. The 1:1 client (1B-05) ran web ↔ web against a local LiveKit server only.
- **Deleting** (`MessageDeletionService`): `scope=me` hides the message for the viewer; `scope=everyone` is allowed for the sender only and also deletes the voice-note transcript.
- **Typing:** a cache key with a 6-second TTL. The app polls it only while its socket is down; otherwise `typing` events carry it.
- **Translation** (`Locale/MessageTranslationService`):
  - Runs inside `toMessagePayload` for each viewer, through OpenAI.
  - Results are cached in `metadata.translations[lang]`.
  - Gated by consent, and limited to 8 remote calls per request (`TranslationBudget`).
- **History and paging (1A-05):** with no query params `GET messages` returns `{messages}` capped at the **newest** 200 (shipped builds use this) and `GET /conversations` the whole list. With `limit`, `before=<sequence>` or `after=<sequence>` messages switch to cursor mode (`{messages, paging}`); `limit`/`cursor` page the conversation list (`{conversations, paging}`). Details: `docs/design/realtime.md` section 5.
- **Not supported:** a video message type (a video picked as a document is sent as a `file`) and reactions.
- **Realtime (server, 1A-04).** Design: `docs/design/realtime.md`. **Built, not live:** production keeps `BROADCAST_DRIVER=null` until the 1A-02 runtime exists.
  - Laravel Reverb, Pusher protocol. One channel kind: `private-user.{id}` (`routes/channels.php`), authorised at `POST /api/broadcasting/auth` with the normal bearer token. There is no shared conversation channel.
  - Events (`app/Events/Chat`, queued, sent after commit): `message.created|updated|deleted`, `conversation.updated` (with a `reason`), `typing`, `receipt`. `ChatRealtime` works out the audience again for every event (`Conversation::allowsParticipant` minus `UserBlock::hiddenUserIdsFor`) and sends the same message object the REST API returns, built per recipient. A failed broadcast never fails the request.
  - Ordering: `messages.sequence` is assigned under the conversation row lock in the insert transaction (`MessageSequencer`), so it is unique per chat and becomes visible in order. Viewers see gaps (blocks, hides, deletes); clients dedupe by id and order by sequence.
  - The socket is only a fast path: the database and the REST cursors are the source of truth, and polling stays as the fallback.
  - **Hard gate:** `BROADCAST_DRIVER=reverb` only once `QUEUE_CONNECTION` is off `sync`. Rollback of the code needs `php artisan gocha:messages-resequence` after rolling forward (realtime.md section 8).

### AI
- **`Ai/MeteredOpenAiClient`** (`chatJson`, `chatText`):
  - Default model `gpt-4o-mini`.
  - A cache-based hourly budget (`gocha.openai.hourly_budget` = 80) and a circuit breaker that alerts through `SuperAdminAlerter` by email.
  - AI output must not contain em or en dashes (`gocha.ai.forbidden_characters`).
- **Catch Up:**
  - The scheduled command `gocha:catch-up-generate` (every 5 minutes, cache lock, at most 40 calls per run) runs `CatchUpBriefGenerator`.
  - For each user who allows AI, it sends the last 20 messages of each conversation. Only the user's own messages and those from senders who consented are included.
  - `CatchUpBriefValidator` checks the result, which is upserted into `catch_up_briefs`.
  - `gocha:catch-up-watchdog` (every 10 minutes) alerts if the heartbeat is stale.
  - `GET /catch-up` reads the stored briefs.
- **Voice-note transcription** (2-08, `docs/design/transcription.md`). **Built, off** (`GOCHA_TRANSCRIPTION_ENABLED=false`).
  - `Chat/VoiceTranscriptionService`: `queue` after a voice upload writes a `pending` row and dispatches `Jobs/Chat/TranscribeVoiceMessage` (id only, after commit). The job reads the file from the private disk, calls `MeteredOpenAiClient::transcribe` (model `gocha.transcription.model`, default `gpt-transcribe`; own hourly key and budget 120; per-sender cap of 3600 s of audio, measured with ffprobe or estimated from size, and 200 notes a day, reserved before the call; one attempt, job timeout 85 s; the row is claimed `pending` -> `processing` so only one worker calls OpenAI), stores text + language, broadcasts `message.updated` (`reason: transcript`), then, when a language was detected, queues one `TranslateVoiceTranscript` per audience language (max 4) through `MessageTranslationService::translateTranscript`, which uses its own hourly budget that never opens the shared circuit. Turning AI off (`POST /profile/ai-consent`) queues `PurgeSenderTranscripts`, which wipes that sender's transcripts and announces them. `MeteredOpenAiClient` takes every hourly budget with an atomic increment, then compares.
  - Gates: kill switch; sender `allowsAiProcessing()` (at queue, job and read time); viewer `allowsAiProcessing()` at read time, otherwise `unavailable` with no text; broadcast lists are not transcribed; a `sync` queue outside local/testing skips it (never OpenAI inside a request). Budget, cap and errors end softly (`unavailable` / `failed`).
  - Never in push previews, logs, the queue or `failed_jobs` (`VoiceTranscriptionTest`).
- **Gocha AI chat** (`GochaAi/GochaAiChatService`): a stateless general assistant over the history the client sends. It has no tools, no database access and stores nothing.

### Other services
- **Auth:**
  - `OtpAuthService`: email OTP, 6 digits, 10-minute lifetime, 5 attempts, sent via Resend.
  - `FirebasePhoneAuthService`: verifies the ID token through identitytoolkit `accounts:lookup`.
  - `ReviewLoginService`, `AccountLinkService`, `DeviceTokenService` (Sanctum token `device:<uuid>`), `AccountDeletionService`.
- **Calls (Phase 1B).** Spike result and design: `docs/design/calls.md` (LiveKit on LiveKit Cloud, the token and webhook contract for 1B-02, ringing plan, end-to-end encryption status per platform). Throwaway proof code is in `spikes/calls/`; nothing in the app or API imports it, and the app has no call dependency yet.
- **Device tokens (1A-17, 1A-18).** Design: `docs/design/auth-tokens.md` (read it before touching auth).
  - Opt-in by header: only clients that send `X-Gocha-Token-Rotation: 1` (new native builds) get expiring tokens. Shipped builds and web keep tokens with no expiry, never hinted or rotated.
  - Sliding expiry: a rotation-era token dies after **180 days without use** (`auth.device_tokens.idle_days`); each use moves `expires_at` forward (written at most daily). `config/sanctum.php` `expiration` stays null on purpose.
  - Rotation: responses carry `X-Gocha-Token-Rotate: due` for grandfathered tokens or tokens older than 14 days. `POST /auth/token/rotate` issues a successor; the old token is retired (10-minute grace) only when the successor is first used, so a lost response costs nothing. Kill switch `GOCHA_TOKEN_ROTATION_ENABLED=false` (do not roll back by reverting code; see the note's rollback hazard).
  - Scheduled daily: `sanctum:prune-expired --hours=24` and `gocha:device-tokens-prune` (unused switch successors). Tokens with no expiry are pruned on the user's next token issue only after 365 days without use.
  - Sign-out revokes the token, its unconfirmed predecessor and its unused successors.
- **Safety:**
  - `ContentFilter` masks blocked terms. It runs in the `saving` hooks of `Message` and `Conversation`, including strings inside metadata.
  - Query-builder `update()` skips those hooks.
  - `UserBlock::hiddenUserIdsFor` works in both directions. Respect it in every new chat or search feature.
- **Business:**
  - `BusinessListingService`.
  - `BusinessChatService` (3-02): `start(user, listing)` refuses in this order: not approved → 404 `NOT_FOUND` (there is no suspended status yet; 3-17), own business → 422 `OWN_BUSINESS`, chat off → 403 `BUSINESS_CHAT_DISABLED`, a block either way → 403 `USER_BLOCKED`. An existing thread is reused (free); a new one counts against `gocha.business_chat.new_per_hour` (10) and `new_per_day` (30) per customer (`GOCHA_BUSINESS_CHAT_NEW_PER_HOUR|_PER_DAY`) → 429 `RATE_LIMITED` with `retryAfterSeconds`. Owner only, no staff accounts. `assertCustomerCanSend` (in `sendMessage`): the customer gets 403 `BUSINESS_CHAT_UNAVAILABLE` once the listing is gone, unapproved or chat-off; the owner can always reply. Conversation payloads carry `businessRole` (`customer|owner|null`) and `business` `{id, slug, name, logoPhotoUrl, acceptingMessages}`.
  - `BusinessPhotoService` (3-07, `docs/design/business-photos.md`): upload, website import, order, cover, delete. `assertRights` is the one rights-statement gate (422 `RIGHTS_STATEMENT_REQUIRED`) and runs before anything is read or fetched. Every file goes through `BusinessPhotoProcessor` (type by content: JPEG, PNG, WebP, GIF; pixel cap from the header before decoding; EXIF orientation applied by its own small reader; re-encoded to JPEG by GD, so no EXIF/GPS; longest side 2048). Imports: only URLs from the latest done website read, Google photo hosts refused first (`GoogleHostedImage`, 422 `GOOGLE_PHOTO_NOT_ALLOWED`) and on every redirect hop, one `ImportBusinessPhoto` job per image on the `website-reader` queue downloading only through `SafeFetcher::fetchImage`; needs the website reader switch. Count limit 12 per listing (pending imports count) under the listing row lock. A gallery cover wins over the old single cover upload; a new single cover upload clears it. Listing and account deletion also delete photo files.
  - `CatalogService` (3-09): catalog CRUD in one transaction with the business row locked (currency rule, item cap, order); `update` re-reads the item with `lockForUpdate`. Never decrements stock. Listing and account deletion also delete catalog photos.
  - **`Commerce/CommerceService`** (3-10, `docs/design/orders.md`): orders and reservations. **Every status change goes through it**: one transaction, rows locked in a fixed order (conversation shared on a create in a chat, the acting user, the business listing, reservation, order, catalog items by ascending id; orders.md section 5), checked against `Support/OrderTransitions` / `ReservationTransitions`, written to `commerce_transitions`. Do not write `orders.status`, `reservations.status` or order stock anywhere else.
    - Order: `draft → awaiting_payment → paid → received → preparing → out_for_delivery → delivered` (delivery) or `→ ready → completed` (pickup); `cancelled`, `expired`, `refunded`. Customer: create, submit, cancel before paid. Owner: fulfilment steps, cancel; a paid order's cancel requests a refund, and `refund: false` is accepted only from `ready` / `out_for_delivery` (else 422 `REFUND_REQUIRED`). Submitting a draft re-checks the business is approved and no block exists. System only: `paid` (`markOrderPaid`, for the 3-14 webhook), `refunded` (`markOrderRefunded`), `expired` (`gocha:orders-expire`, every minute). A total of 0 is paid at once.
    - Reservation: `requested → confirmed | declined → completed | no_show | cancelled`, for a `service` item. Capacity `orders.reservations.capacity_per_service` (1) overlapping bookings per service. Q12: `orders.reservations.payment` `none` (default) or `full`; a paid one has a linked order (`kind = reservation`) and cannot be confirmed before it is paid.
    - Stock is decremented at creation under the item locks and given back on cancel / expiry before `preparing`. Creation is idempotent per customer and `idempotencyKey`. Stale or invalid moves answer 409 `ALREADY_IN_STATUS` / `INVALID_TRANSITION` with the current `status`.
    - In a create transaction the locks (`lockForCreate`) must be the first statements, and the caps (5 unpaid orders, 5 pending reservations per customer) are counted after them (MySQL snapshot; see orders.md section 5). Audit `reason` is a code from `Support/CommerceReason`. `idempotency_key` is `ascii_bin` on MySQL/MariaDB (case-sensitive).
    - **Deletion** (orders.md section 9): account deletion and business deletion are never refused. `settleAccountDeletion` / `settleBusinessDeletion` cancel, as the system, the business's open orders and reservations (`business_deleted`, refund requested if paid) and the deleting customer's unpaid orders and open reservations (`customer_deleted`). A deleted customer's paid orders in fulfilment keep their address until terminal, then `moveOrder` clears it. `markOrderPaid` on an order whose business is gone records a late payment and requests a refund, never `paid`. `AccountDeletionService` and `BusinessListingService::delete` read before their transaction and lock conversations first.
    - **Built, not live:** no screen uses it, nothing sends realtime or push for it, and nothing can pay until 3-14 (`gocha:orders-dev-pay` works in `local` / `testing` only).
  - `GoogleBusinessImportService` imports from a Maps URL plus the Places API, It no longer fetches or stores Google reviews (Places policy: only `place_id` may be stored). `POST /businesses/mine/{id}/sync-reviews` is a no-op kept for shipped builds, and payloads always return `googleReviews: []`. It no longer fetches Google photos either: import prefills only name, address, website, category, description and Maps URL, and logo/cover come only from the owner's upload. Old clients' `logo_import_path`/`cover_import_path` are ignored. `php artisan gocha:purge-google-import-photos [--dry-run]` (run once after deploy) clears listing logos/covers byte-identical to a `business-imports/` file, then deletes that folder.
  - **Safe website reader** (3-04, `docs/design/website-reader.md`; read it before touching anything that makes an outbound request to a user-supplied address). `app/Services/WebsiteReader/`: `SafeUrl` (strict own URL parser: http/https, no userinfo, ports 80/443 only, one IPv4 spelling, internal names refused), `IpGuard` (IPv4 blocklist, IPv6 allowlist `2000::/3`), `HostResolver`/`DnsHostResolver`, `SafeFetcher` (the only requester: resolves, checks every address, pins cURL with `CURLOPT_RESOLVE`, never lets cURL follow redirects and re-checks each hop, max 3, env proxies off, body cut at the cap while streaming by `CappedSink`), `RobotsRules` (RFC 9309; 4xx = allow all, 5xx/429/network error = disallow all), `HtmlExtractor` (visible text, title, description, JSON-LD as data, image URLs only, phone/email/address hints), `WebsiteReader` (home page plus up to 4 same-site pages by keyword), `BusinessWebsiteReadService` (limits, claim, store). Job `Jobs/Business/ReadBusinessWebsite` carries the read id only and runs on its own queue `website-reader`: **production needs the separate supervisor program `gocha-website-reader` with `numprocs=1`** (`scripts/server/provision-runtime.sh`); `gocha-queue` does not serve that queue, and staging has no such program yet. Each host is resolved once per read and no DNS lookup starts after the read's deadline. The final save is guarded (failure = `save_failed`, logs class name and read id only) and the stored result is capped at 1 MB (JSON-LD dropped first, then text cut; `result.truncated`). User agent `GochaBot/1.0 (+https://gocha.ai)`. Config `gocha.website_reader` (kill switch `GOCHA_WEBSITE_READER_ENABLED`, **off by default**; refuses with 503 on a `sync` queue outside local/testing; `blocked_addresses` from `GOCHA_WEBSITE_READER_BLOCKED_IPS` = the server's own public IPv4/IPv6, IPs or CIDRs, refused by `IpGuard`; production example `212.47.68.106` in `.env.example`). **Everything in `business_website_reads.result` is untrusted text from the public web**: 3-05 must pass it to the model as data in a delimited field, never as instructions, and never log it. Image URLs are not address-checked when stored; 3-07 downloads picked ones only through `SafeFetcher::fetchImage` (image types only, own size cap, everything else unchanged; `fetch()` stays HTML-only / any for the reader). Tests use `tests/Support/FakeWebsite` (fake DNS + Guzzle handler, no network).
- **Other:** `StatusService` (expiry plus hourly `gocha:status-prune`), `ProfileCardService`, `CommunityGroupJoinService`, `GooglePlacesClient`, `VerificationService`.

### Tests
- `tests/Feature` has 65 files and `tests/Unit` 3 (762 tests: 751 passing and 11 MySQL-only skipped on SQLite at the last run; `CatalogTest` added in 3-09; `BusinessDirectoryTest`, `BusinessChatTest`, `BusinessVerificationUploadTest` in 3-01..3-03; `WebsiteReaderFetchTest`, `BusinessWebsiteReadTest`, `Unit/WebsiteReaderUrlGuardTest` in 3-04; `OrderTest`, `ReservationTest`, `CommerceDeletionTest`, `CommerceConcurrencyTest` in 3-10; `tests/Feature/Admin/` (auth, roles, audit, hardening, lockout concurrency: 51 tests) in 3-16; `SvgUploadRefusedTest` (every upload path refuses SVG/HTML) after the PR #99 review; the MariaDB CI job also runs `tests/Feature/Admin`, which proves the audit-log triggers on MariaDB). Run with `php artisan test`. Write tests only for core rules (`docs/PLAN.md` 7.1): no UI or simple CRUD tests.
- phpunit uses **SQLite :memory:**, while production is MySQL/MariaDB. Avoid MySQL-only SQL and JSON queries that behave differently. The Phase 1A migrations have run only on SQLite (and the sequence migration on MySQL 9.6), not on MariaDB. `CommerceConcurrencyTest` (3-10) is the exception: real concurrent processes, skipped on SQLite, run by the CI job "API row-lock tests (MariaDB)" or locally with `DB_CONNECTION=mysql DB_DATABASE=<empty test db> php artisan test --filter=CommerceConcurrencyTest` (it wipes that database).
- Cache, session and mail use array drivers; QUEUE is sync; broadcasting is `null`; `OPENAI_API_KEY=test-openai-key`. Realtime and push tests use fakes (`Event::fake`, a fake `PushSender`, `Http::fake`).
- Web admin tests use `Tests\Support\ActsAsAdmin` (`makeAdmin()`, `signInAdmin()`, `adminGet()`, `adminPost()` with the CSRF token, `assertAdminErrors()`): CSRF is enforced in these tests and errors live in the admin session, not the app's.
- Usual pattern: `RefreshDatabase`, then `User::factory()->create()` (state `aiEnabled()`), then `$this->actingAs($user)->postJson('/api/...')->assertJsonPath(...)`. Other models are created with `::create()` or `forceFill`.

## 3. App (`mobile/gocha-app/`)

### Bootstrap and navigation
- **Entry points:**
  - Native: `index.js` registers `App.tsx` as `GochaApp`.
  - Web: `web/main.tsx` (Vite input `web/index.html`).
  - `App()` awaits `hydrateDeviceState()` (saved accounts, each account's chat state, theme) before rendering.
- **Provider order (do not reorder):** `BootstrapErrorBoundary > SafeAreaProvider > ThemeProvider > AccountsProvider > AuthProvider > LanguageProvider > ChatProvider > AccountSettingsProvider > AppShell`.
- **AppShell:** fonts, then auth loading, then a splash of at least 1400 ms, then `NavigationContainer`. `SessionBackGuard` stops Back from signing the user out (Android back button and web popstate).
- **Root stack** (`App.tsx`): `Main`, `PublicProfileCard` (deep link `c/:slug`), `StatusViewer`, `StatusComposer`.
- **Auth gate** (`useAuthGate().appPhase` in `src/context/AuthContext.tsx`):
  - `auth` shows `AuthNavigator` (AuthWelcome → Email → Otp).
  - `onboarding` shows `OnboardingScreen`.
  - `consent` (terms and AI consent) shows `ConsentScreen`.
  - `main` shows `RootNavigator`.
- **Tabs** (`src/navigation/RootNavigator.tsx`, custom `MainTabBar.tsx`):
  - ChatsTab (`ChatsStackNavigator`), CatchUpTab, DiscoverTab (`DiscoverStackNavigator`: DiscoverHub, BusinessDetail `{slug, listing?}`, BusinessListingForm), SettingsTab (`SettingsStackNavigator`).
  - CallsTab: with calls off a web-only placeholder (no tab on native); with `calls.enabled` the call history on every platform (1B-08).
- **Adding a route:**
  1. Update `src/navigation/types.ts`.
  2. Register it in the navigator.
  3. Add it to the tab-bar-hide lists (`chatsTabBarStyle`, `discoverTabBarStyle`) if it is a full-screen child.
  4. Add it to the `linking` config if it should be deep-linkable.

### State
- **`AccountsContext`:** saved accounts, active account, add/switch/link/unlink. It sets the bearer device token through `applyActiveToken` / `setActiveDeviceToken`. Never set tokens directly. Silent rotation is `accounts/tokenRotation.ts` (single flight per token; the new token is written to disk before it is used and stored on the account that owns the old one). Switching sends the target account's stored token, one switch at a time.
- **`AuthContext`** (641 lines): user, OTP, review login, phone, onboarding, consent, profile, sign-out, delete, and `appPhase`.
- **`AccountSettingsContext`:** `/api/me/settings` for the active account, optimistic saves with rollback.
- **`LanguageContext`:** `t(key)`, language, RTL.
- **`ThemeContext`:** `useGochaTheme`, `useThemeStyles`.
- **`ChatContext`** (`src/chat/ChatContext.tsx`, about 2360 lines): messages live in `messageStore` (see "Realtime client"), but everything else re-renders every consumer. It holds:
  - chats, messages, drafts, lists and labels, preferences, filters, selection;
  - pin, archive, mute, lock and hide, plus PINs;
  - disappearing-message overrides (30-second tick);
  - group and broadcast creation, `actOnMessage`, Gocha AI chat.
- **Persistence:**
  - `memoryKv.ts` writes through to disk (`persistentKv.ts` on native, `persistentKv.web.ts` with localStorage on web). `App.tsx` (`hydrateDeviceState`) loads it from disk before the first render.
  - **Tokens on native are in the Keychain / Keystore** (1A-17, `react-native-keychain`; iOS `AfterFirstUnlockThisDeviceOnly`, Android AES-GCM without biometrics). Only the saved-accounts value `gocha.accounts.v1` (which holds the device tokens) goes there; every other key stays in AsyncStorage. A one-time migration moved it from AsyncStorage. If the secure store cannot be read, the accounts are "unknown", not empty, and nothing overwrites them (`docs/design/auth-tokens.md` section 6). Web keeps tokens in localStorage.
  - Through memoryKv, both platforms keep: accounts (`accounts/accountStore.ts`), the theme mode (`theme/themeStore.ts`, one per device), and per-account chat state: drafts, lists, labels, disappearing overrides, chat settings with the lock PINs, and a copy of the chat flags (`chat/accountScopedKv.ts`, keys `<base>:<userId>`). Sign-out and account deletion call `clearAccountState(userId)`.
  - Mute, hidden and locked chat flags are **owned by the server** (1A-09): columns on `conversation_participants`, returned on every conversation row (`muted`, `mutedUntil`, `hidden`, `locked`) and set with `PUT /conversations/{c}/preferences`. `chat/chatPreferencesStore.ts` applies a change at once, rolls it back if the save fails, and keeps a per-account device copy (`gocha.chat.flags.v1:<userId>`).
  - The hidden-chats PIN and the chat lock PIN are **device-only** (`gocha.chat.preferences.v1:<userId>`, with the swipe settings). They are never sent to or stored on the server, and sign-out clears them: a chat that is still locked then asks for a new PIN on that device.
  - To persist something new, use memoryKv and add its key to a `hydrateMemoryKv` call that runs before it is read.
  - **Push device id** (1A-10, `src/push/deviceId.ts`): one random UUID per install, `gocha.device.id.v1` in AsyncStorage (native) or localStorage (web), deliberately **not** the Keychain, so an uninstall or data wipe gives a new id. Sign-out keeps it. Sent as `X-Gocha-Device-Id` on `/auth/logout`, `/auth/clear-session` and `/accounts/unlink`; if storage fails the header is left out, never the request.

### API layer
- **Paths:** `src/config/api.ts` holds `API_BASE_URL` (the web origin, or `https://app.gocha.ai` on native), `API_PATHS` (strings or functions) and `LEGAL_URLS`.
- **Client:** `src/api/client.ts` (about 1890 lines). Always go through `apiRequest<T>()`. It:
  - sends `credentials: 'include'`;
  - adds `X-XSRF-TOKEN` from the cookie;
  - adds `Authorization: Bearer <deviceToken>` when a token is set;
  - on native, sends `X-Gocha-Token-Rotation: 1` and starts a silent rotation when a response says `X-Gocha-Token-Rotate: due`;
  - primes `/sanctum/csrf-cookie` before non-GET requests and retries once on 419;
  - throws `ApiError`, which you display with `src/api/formatApiError.ts`.
  - Uploads with progress use `apiUpload` (XMLHttpRequest, same auth headers).
- **Auth model:** a Sanctum cookie session on web, a bearer device token on native. There is no refresh token. Native tokens from new builds expire after 180 idle days and rotate silently; web and shipped-build tokens never expire. A failed rotation (401, 429, 5xx, network, disk) keeps the old token and never signs anyone out.
- **Adding an endpoint:**
  1. Add the path to `API_PATHS`.
  2. Add a typed function in `client.ts`, or in `src/chat/conversationApi.ts` for chat calls.
  3. Call it from a context or screen.
  4. Add a Jest test only if it is core logic (`docs/PLAN.md` 7.1).
  - Message mapping is in `src/chat/messageMapping.ts` (`mapMessageRecord`, previews).
- **Realtime client** (1A-06, design in `docs/design/realtime.md` section 6):
  - **Switch:** `GET /api/meta` carries `realtime: {key, host, port, scheme, path}` or `null`. The server sends it only when `BROADCAST_DRIVER=reverb`, `REVERB_APP_KEY` and `REVERB_CLIENT_HOST` are all set (`config/gocha.php` `realtime.*`, env `REVERB_CLIENT_HOST|PORT|SCHEME|PATH`). `null` means no socket and the app polls exactly as before. There is no app build flag.
  - **Socket:** `src/realtime/userSocket.ts` (`UserSocket`): one pusher-js socket for the active account, subscribed to `private-user.{id}`, channel auth through `apiRequest` (`POST /api/broadcasting/auth`) with that account's token. It reconnects with backoff and jitter, pauses in the background on native and resumes on foreground or when the network returns. Socket and channel-auth failures only set the status to `down`; they never touch the session.
  - `pusherClient.web.ts` loads `pusher-js`; `pusherClient.ts` (native) loads `pusher-js/worker`, because the `react-native` build needs the NetInfo native module, which the app does not ship.
  - **Message store:** `src/chat/messageStore.ts` (`MessageStore`) holds every chat's messages outside React. Read it with `useChatMessages(chatId)`; `useChatTyping(chatId)` and `useRealtimeLive()` are the other two hooks (all from `ChatContext.tsx`). It dedupes by id, orders by `sequence`, replaces an optimistic row with the server copy, and takes the sequence from the newest copy.
  - **Sync:** `src/chat/messageSync.ts` (`syncChatMessages`) fetches the newest page, then `after=` pages only when that page does not reach what the chat already holds. `src/chat/chatSync.ts` (`ChatSync`) routes socket events, buffers them while a chat is being fetched, and catches up after every (re)connect. Events apply only to chats fetched since the socket last connected.
  - **Delivered:** a message that arrives by socket is never fetched, so the app calls `GET /conversations?limit=1` (at most every 4 s) to mark it delivered. An open chat calls `POST read`.
  - **Signed media URLs:** open chats refetch a wide page on foreground, and once when a media element fails to load (`refreshExpiredMedia`).
- **Polling** (the fallback; never removed):
  - `ChatDetailScreen`: messages every 4 s and typing every 2 s. While the socket is live: messages every 45 s, no typing poll.
  - A poll without a live socket rereads the newest 200 messages (translations, ticks and votes of older messages depend on it). With a live socket it rereads the newest 50.
  - Request budget (60 a minute per user): mark-read is sent at most every 5 s per chat, the delivery acknowledgement every 4 s, a catch-up every 10 s, and only one list fetch runs at a time.
  - A text that fails to send for a reason a retry can fix (no connection, 429, 5xx) stays in the chat as not sent with "Try again", like uploads.
  - `ChatsScreen`: the list every 8 s while focused; every 60 s while the socket is live.
  - Catch Up: every 60 s with backoff.
  - Unread counts for other accounts: every 30 s.
  - The conversation list every 30 s from anywhere in the app while there is no live socket, the page is visible and message notifications are on (`InAppMessageBanner`; it is how the banner learns of a message in another chat).
- **Notifications client, part A** (1A-10, no Firebase yet):
  - `src/push/pushRegistration.ts`: `PushTokenSource` (`getToken`, `onTokenRefresh`, `platform`); the default `noPushTokenSource` has no token, so nothing is sent. `registerPushToken` PUTs `/api/me/push-token` once per saved account with that account's own bearer (`credentials: 'omit'`), `unregisterPushToken` DELETEs it. `AccountsProvider` calls them; part B only calls `setPushTokenSource` with the FCM implementation.
  - In-app banner (`src/notifications/InAppMessageBanner.tsx`, rules in `messageBanner.ts`): socket `message.created` for a chat not on screen (`ChatSync` `onIncoming`), or a list refresh where a row's unread count and activity both rose (polling; only messages under 2 minutes old). No banner for own messages, muted chats or lists, blocked chats, the open chat, or with message notifications off; "Gocha / New message" for hidden or locked chats, previews off, settings not loaded yet, or a chat not in the list yet. The polled path is skipped while the socket is live, and the 30 s poll skips a tick when a complete list arrived in the last 25 s. One line, 4 s, a newer one replaces it; tap opens the chat.
  - Chat links (`src/notifications/chatLink.ts`, `ChatLinkRouter.tsx`): `openChatFromNotification({accountId, conversationId})` for part B's notification tap; on web `web/main.tsx` takes `/?account=&conversation=` from the address and removes it. `planChatLink` decides: the active account opens the chat; another account saved here with a token is switched to for an in-app request, but an address-bar link (untrusted) first asks "Switch to <name>?"; any other account gets the chat list. Link switches use `switchAccount(id, { keepOnFailure: true })`, so a refused switch never removes the saved account. Hidden chats open Hidden chats and locked chats the chat lock screen first. Requests expire after 20 s. Nobody is signed out.

- **Calls client** (1B-05 1:1, 1B-06 group, 1B-08 history; `src/calls/`, screens in `src/components/calls/`):
  - **Switch:** `calls.enabled` from `GET /api/meta`. False (production today) or absent: no call button, no call poll, the SDK never loads. A `CALLS_DISABLED` answer also turns it off.
  - **Engine:** `CallEngine` (one per signed-in account, made by `CallProvider`, read with `useCalls()`) drives the REST API in `callApi.ts` (every request sends `X-Gocha-Device-Id`) and the pure reducer `callState.ts` (a call never moves back ringing < active < final; a call that is over on this device never rings or reopens). Error codes: `CALL_IN_PROGRESS` answers the given call, `ALREADY_IN_CALL` shows a sheet offering to leave that call, `CALL_ANSWERED_ELSEWHERE` stops ringing, `CALL_ENDED` / `USER_BLOCKED` / `CALLS_DISABLED` end with a message. No call error can sign anyone out.
  - **Events:** `UserSocket` passes `call.*` to `calls/callEvents.ts`, which also carries the socket's live state. Not live: `GET /api/calls/{id}` every 2 s while a call rings or runs, and `GET /api/calls?limit=1` every 5 s in the foreground to find an incoming ring. Live: a 15 s safety poll during a call only.
  - **Media:** LiveKit (`livekit-client` 2.26.3, `@livekit/react-native` 3.2.0, `@livekit/react-native-webrtc` 150.2.0, pinned). `media/loadCallMedia(.web).ts` imports the SDK on the first call (web: its own ~171 KB gzip chunk; native: `registerGlobals()` runs then, not at launch). `media/livekitMedia.ts` is the shared room logic. A lost room asks `POST /calls/{id}/token` and joins again (3 tries); a room closed by the server ends the call with the server's outcome; `DUPLICATE_IDENTITY` means another device of this user took the call. Microphone denied or failed: the call goes on muted with a short notice.
  - **Encryption (1B-07):** every call request sends `X-Gocha-Call-E2EE: 1` (`callHeaders()` in `callApi.ts`). When the join has `e2ee`, `livekitMedia.ts` (`prepareE2ee`) joins with LiveKit shared-key encryption or not at all.
    - Web: `media/e2ee.web.ts` (`ExternalE2EEKeyProvider` + the worker, imported with `?worker`); its chunk and `assets/livekit-client.e2ee.worker-*.js` (about 100 KB) are fetched only when an encrypted call connects. Native: `RNKeyProvider` + `RNE2EEManager` in `loadCallMedia.ts`. Both pass the server's base64 text as the shared key as it is.
    - Order: key to the provider, connect, `setE2EEEnabled(true)`, wait until the room reports it (5 s cap), then publish.
    - **Fails closed, keep it so:** `parseCallJoin` treats any non-null `e2ee` as asked for; a value that is not base64 of 32 bytes at index 0 ends the call with "Update Gocha" (`E2eeUnsupportedError`); no browser support, a worker that does not start, a refused key or a local track that is not marked encrypted ends it with "Couldn't encrypt this call on this device" (`E2eeSetupError`, or the `e2eeFailed` media event after the join). None of these retries or joins a plain room. `CALL_UPDATE_REQUIRED` from the server also shows "Update Gocha". The session records whether its first join was encrypted (`session.e2ee`); a later join or token without `e2ee` ends the call with `encryptionFailed`. Native caveat: the first frames of a track may leave unencrypted (`docs/design/calls.md` section 4) until a real-device packet capture proves otherwise. `RoomEvent.EncryptionError` is only counted and logged.
    - The in-call screen shows a small lock and "Encrypted" (`snapshot.encrypted`) only while the call is encrypted and every track of everyone in the room is. Do not word it more strongly: the server holds the key.
    - The key is only in memory for the length of the call (never in memoryKv, logs or state snapshots).
  - **Session:** sign-out, delete account and account switch call `endCallsBeforeSessionChange()` first (hang up with the old token, 3 s cap), then the engine is dropped. A disposed engine owns no call: a room that connects after dispose is disconnected at once, and no recover runs. Call requests are bound to the engine's account (`accountBoundRequest`): after a switch they fail with `ACCOUNT_CHANGED` instead of going out with the new account's token.
  - **Screens:** `CallOverlay` (above the navigator, in `App.tsx`) has incoming, outgoing, in-call (video, self-view, mute, camera, flip, speaker on native, duration, "Poor connection" from LiveKit quality or this client's own audio loss or jitter, read from getStats every 4 s, `qualityPolicy.ts`) and a short ended state ("You were disconnected" when a long outage took this device out of a group call that goes on; Join from the banner). `ChatCallButtons` in the 1:1 and group chat headers; `CallLogRow` draws message type `call` ("Voice call · 2:14", "Missed voice call", tap to call back). `IconButton` was added to `components/ui`.
  - **Ring:** in-app only while the app is open: vibration on native (`ringer.ts`), a Web Audio tone on web (`ringer.web.ts`). OS ringing with the app closed is 1B-03/1B-04. A `call.ringing` event rings only after `GET /api/calls/{id}` says it still rings for this user. Local ring cap `RING_CAP_MS` (55 s = server 45 s + 10 s): an incoming ring then ends as missed, an outgoing one is cancelled as no answer, even offline.
  - **Native setup:** Android `CAMERA`, `MODIFY_AUDIO_SETTINGS`, `BLUETOOTH_CONNECT`, `ACCESS_NETWORK_STATE`, `VIBRATE` (camera feature optional); camera and microphone are asked at call time, `BLUETOOTH_CONNECT` is declared but not asked yet (1B-04). The LiveKit library's `MediaProjectionService`, `FOREGROUND_SERVICE` and `WAKE_LOCK` are removed in the manifest (no screen share; 1B-04 adds the phoneCall service), and its legacy `BLUETOOTH`/`BLUETOOTH_ADMIN` get `maxSdkVersion=30`. `LiveKitReactNative.setup` then `enableMediaProjectionService = false` in `MainApplication.kt`. iOS: `LivekitReactNative.setup()` in `AppDelegate.swift`, camera and microphone strings mention calls, and the Podfile starts with the `livekit/podspecs` and `cdn.cocoapods.org` sources (calls.md section 2). No `voip`/`audio` background mode yet (1B-03), so a call drops when the iOS app goes to the background.
  - **Group calls (1B-06):** the call buttons also show in group headers (`isCallableGroup`); starting one in a group that has a live call answers `CALL_IN_PROGRESS` by joining it. `GroupCallBanner` under the group header shows "Call in progress · Join" from `engine.watchChat` (`GET /conversations/{id}/calls/active` when the chat opens, on `call.*` events for it, and every 5 s only while calls are on, the socket is down and the app is in front). `engine.join(call)` accepts a live call without ringing (session `join: true`; a network failure ends it as `failed` instead of ringing). Rules: someone else declining, missing or leaving never ends the call here; hanging up a group call that was answered is a leave with outcome `left` (the call goes on, the banner offers it again, even though the id is in `finished`); an incoming group ring rings even when the call is already `active` (someone else answered first); a second ring while in a call is still ignored; `CALL_GROUP_TOO_LARGE` (start or join) ends with `tooLarge`. The session keeps the server's participant list (`participants`, read again after `call.*` events, debounced 300 ms). Media: one `video` event carries the local and remote video and `remotes` (each remote's user id, mic, speaking, camera; loudest first); the engine notifies only when that changes. Groups only: an audio-only fallback in `livekitMedia.ts` on this client's own quality (poor for 4 s unsubscribes every remote video, good for 15 s subscribes again, and that wait doubles to 30, 60, 120 s while it keeps falling back within 3 min, `qualityPolicy.ts`; the timer restarts only when the local state flips), on top of adaptive stream and dynacast, and "Poor connection" is about this client only. A voice call never publishes the camera, even when a video tap was adopted into it (`CALL_IN_PROGRESS`, glare). Join while in another call shows the already-in-call notice. The banner is not read while this device is in a call in that chat (read once when it ends); a 403 or 404 hides it. Chat screens, the header buttons and the Calls tab read `useCallsEnabled` / `useCallState(selector)` / `useCallActions`, not `useCalls`, so they do not re-render on call updates. Screens: `GroupCallStage.tsx` has the active-speaker view (voice), the paged video grid (4 tiles a page on phones, 6 from 700 px, 9 from 1024 px; only the visible page renders video) and `CallParticipantsSheet` (in call / ringing / not in call, mic off).
  - **Calls tab (1B-08):** `screens/calls/CallsScreen.tsx`. Calls on: `GET /api/calls` cursor paged (`callHistory.ts`: `toHistoryRow`, `historyReducer`), direction, missed in red, voice or video icon, time, duration when this user took part; tap a 1:1 row to call back, a group row (or a chat that cannot be called) to open the chat; refresh on focus and when a call ends here. Calls off: unchanged, web keeps the "Coming soon" placeholder and native has no tab (`RootNavigator` reads `useCallsEnabled()`).
  - **Load and network test (1B-10):** `docs/design/calls-load.md`, harness `tests/load/calls/` (`up.sh` LiveKit + MariaDB + API + web build, `clients.mjs` N headless pages with getStats, `tc netem` by port for one participant's link, `server-load.mjs`, `down.sh`). Chromium's CDP packet loss does not reach WebRTC; latency and throughput only for connections made after they are set. One laptop: good at 3 video / 8 voice; LiveKit alone 16 video / 32 voice with 0% loss. The fallback kicks in after 8-12 s and video returns 18-28 s after recovery, and its flapping on a lasting weak link, the missing "Poor connection" at 5-15% loss, dropped webhooks, the RemoveParticipant 404 log noise and "Call ended" after an outage are fixed (findings in calls-load.md). `max_group_participants` is 8.
  - **Not verified:** a call on a real device or between web and native in this app, network switches, Safari, the audio-only fallback on a real weak network, the token-rejoin path after a lost room (never triggered in 1B-10). The 1B-10 fixes (fallback backoff, stats-based "Poor connection", reconcile, "You were disconnected") are covered by unit and feature tests only and were not re-run under the load harness; the stats read was not run on iOS or Android. A 3-person group video call and a group voice call ran in headless Chromium against local Laravel + LiveKit 1.14 (ring, decline then join from the banner, three decoding videos and two remote audio tracks on each page, leave while the others go on, history row). Encrypted calls (1B-07) ran web ↔ web only, through the proof page `web/call-proof/` (the real engine and media code, no screens; `spikes/calls/README.md`, "App call proof"): 1:1 and 3-person group, and a wrong key decodes nothing. Encrypted calls on Android, iOS, Safari and Firefox never ran in this app; the "Encrypted" label was not looked at on a screen.

### Platform split (web vs native)
- **`.web.ts(x)` twins:**
  - `accounts/persistentKv`, `branding/{characterAvatar,logo}`
  - `chat/{pickMedia,voiceRecording}`
  - `theme/{index,tokens,fonts,palette,themeStore,contrast}`
  - `components/chat/VoiceMessagePlayer`, `components/auth/RecaptchaSlot`, `components/brand/CtaButton`
  - `components/app/{AccountLogoButton,DropdownMenu,HeaderOverflowMenu,ProfileAvatar,UniversalLoader}` (the `AnimatedHamburgerMenu` web twin was removed in 2-03 batch C; web uses the shared file). The web menus flip their `anchor` side in RTL, since raw CSS does not mirror.
  - `realtime/pusherClient` (native loads `pusher-js/worker`, web loads `pusher-js`)
  - `calls/ringer`, `calls/media/loadCallMedia`, `components/calls/CallVideoView`
  - When you change a shared component, **change its twin too**.
  - The ui `Switch` passes `dir="ltr"` to react-native-web's switch root on web (3-09): under `DirectionScope` the thumb's `marginStart` resolved to the right and the "on" thumb sat outside the track in Arabic.
- **Native flags:**
  - `MEDIA_PICKING_SUPPORTED = true` (`chat/pickMedia.ts`, 1A-12): system photo picker, camera and document picker. Picked media goes through `toUploadFile()` (native FormData needs `{uri, name, type}`, not a Blob).
  - `VOICE_RECORDING_SUPPORTED = true` (`chat/voiceRecording.ts`, 1A-13): mono AAC `.m4a`/`.mp4` (`audio/mp4`), played by the shared native `VoiceMessagePlayer`.
  - `PHONE_SIGN_IN_SUPPORTED = Platform.OS==='web'` (`auth/phoneSupport.ts`; phone sign-in uses the Firebase web SDK with reCAPTCHA). Native phone sign-in is 1A-21, not built.
  - So native sends images, voice notes and files, but **has no phone sign-in**. Native video playback (status viewer, chat video bubble) is still a placeholder icon.
- **Web-only APIs** (`document`, `window.location`, `localStorage`, `navigator.clipboard`) must be guarded with `isWebClient()` or a `typeof` check, or they crash native.
- **Native permissions** (1A-12, 1A-13, 1A-22, 1B-05): iOS `NSCameraUsageDescription`, `NSMicrophoneUsageDescription`, `NSPhotoLibraryUsageDescription`. Android: `INTERNET`, `RECORD_AUDIO`, and for calls `CAMERA`, `MODIFY_AUDIO_SETTINGS`, `BLUETOOTH_CONNECT`, `ACCESS_NETWORK_STATE`, `VIBRATE` (photos still use the system camera app); no storage permissions; the biometric permissions `react-native-keychain` merges in are removed. Update `PrivacyInfo.xcprivacy` and the store sheets when you add one.

### Chat UI
- **Message types:** `src/chat/types.ts` (`text|image|video|voice|sticker|emoji|file|offer|poll|rsvp|ride|call`). `call` is mapped only when the payload has `call{}`; otherwise it falls back to a text bubble.
- **Rendering:** `components/chat/MessageBubble.tsx` switches on the type.
- **Group posts:** drawn by the structured card since 2-05. `GroupPostCards.tsx` (OfferCard, PollCard, RsvpCard) is only the fallback for a post with no `card` (cached from a server older than 2-02). Created with `GroupPostComposer.tsx` (unchanged).
- **Structured card (2-02, 2-05):** `components/ui/StructuredCard.tsx` draws only from `message.card` (parsed in `structuredCardModel.ts`, words in `i18n/cardStrings.ts`); unknown `card.type` or a newer `card.version` shows title + rows + "Update Gocha to respond". `MessageBubble` draws every message with a `card` through it. Taps go through `actionRequest` / `choiceRequest` (a choice sends `selected` = the opposite of what it showed); no optimistic UI: the pressed control shows a spinner and the new card comes from the `act` answer and `message.updated`. A refused tap rereads the chat. 2-07: the ride date/time rows are formatted on the client for the app language (`chat/cardLocale.ts` `localizeCardRows`, `utils/localeDateTime.ts`), only when the row text still equals the raw `post.ride` value; the server keeps sending raw `Y-m-d` / `H:i` (contract unchanged). RSVP `when` is free text, left as typed. RTL: the card sets `direction` plus a web `dir`, and user text is wrapped in first-strong isolates (`isolate()` in `structuredCardModel.ts`) so the footnote and rows align right in Arabic without flipping Latin text.
- **Composer:** `ChatComposer.tsx` (529 lines) hides attach and mic based on the flags.
- **Adding a message type:**
  1. Add it to the backend `MessageType` and to `sendMessage` validation and handling.
  2. Add it to `chat/types.ts`.
  3. Map it in `messageMapping.ts`.
  4. Add a case in `MessageBubble`.
  5. Add the send path in `conversationApi.ts`, `ChatContext` and `client.ts`. Uploads use `deliverUpload` (progress and retry) and `apiUpload`.
  6. Update the tests.

### Theme and i18n
- **Theme** (`src/theme/`):
  - `palette.ts`: semantic colours (2-01): `background`, `surface`, `surfaceAlt`, `text`, `textSecondary`, `border`, `primary`/`onPrimary`, `primaryText`, `primarySoft`, `danger`/`onDanger`, `dangerText`, `success`, `warning`, `badge`, their `*Soft` fills, `scrim`. Primary `#1B00D8`. WCAG AA text contrast is a test (`__tests__/themePalette.test.ts`). The old Neon Cyber names (`foreground`, `card`, `cardForeground`, `muted*`, `accent`, `secondary`, `destructive*`, …) are `@deprecated` aliases onto these; most screens still use them until 2-03.
  - **Light is the default** (2-01). `theme/themeStore.ts`: key `gocha.theme.mode.v1`, written only by Settings → Appearance; no saved value → light, saved `dark`/`light` kept. Before 2-01 the default was dark, so people who never touched the switch move to light. `web/index.html` paints the saved theme before the bundle loads.
  - `tokens.ts` (+ `tokens.web.ts`, change both): `spacing` (`xs..xl` = 4/8/12/16/24), `text` (largeTitle, title, body, label, caption, small), `radii`, `sizes` (touch 44, header 56, icons, avatars), `elevation` (`boxShadow`), `typography` (legacy sizes).
  - Use it as `const { theme } = useGochaTheme()`, then `theme.colors.*`. `ThemeProvider initialMode=…` is a scoped preview that never saves.
  - **Design system** (`docs/design/design-system.md`): `src/components/ui/` has `Button`, `IconButton`, `ListRow`, `ScreenHeader`, `Sheet`, `TextField` (1A-03) and `Avatar`, `Badge`, `Banner`, `Chip`, `EmptyState`, `SegmentedControl`, `Skeleton`/`SkeletonRow` (2-01), `Switch` (2-03), `Checkbox` (3-07). Component gallery: `src/screens/dev/ComponentGalleryScreen.tsx`, Settings row and route exist only when `__DEV__`. Screens not yet restyled still hard-code spacing and font sizes until their 2-03 batch.
  - **2-03 batch A (restyled):** Settings and every sub-screen, profile cards (list, add, edit, requests, detail, public page), Edit profile, statuses (list, viewer, composer), `BrandText`, app `Avatar`, `ProfileAvatar`, `UnreadDot`, `BootstrapErrorBoundary`. Settings screens are built from `SettingsPage` + `SettingsGroup` (`components/app/SettingsGroup.tsx`) + `ListRow`. Media screens use the `media`/`onMedia*` tokens. `ProfileAvatar` is the ui `Avatar` (photo, else initials); on web a stored SVG avatar is drawn over the initials, the generated character avatar is gone. Behaviour of sign out, delete account, hidden-chat PIN and linked accounts is unchanged.
  - **2-03 batch B (restyled):** welcome, sign in / create account (review login fields), code, onboarding, consent, Discover (Around Me, Businesses, business page, listing form, `IndustryPicker`, `AddressAutocompleteField`), Catch Up. Signed-out and first-run screens share `components/auth/AuthLayout.tsx`. `BootstrapErrorBoundary` shows a ui `EmptyState` inside its own `ThemeProvider` (saved theme) and reads the device language itself, since it sits above every provider.
  - **3-01..3-03:** `screens/businesses/BusinessesScreen.tsx` (Discover → Businesses on `GET /businesses`: debounced search, category chips, "Show more" paging, skeleton / error / empty states), `components/business/BusinessCard.tsx`, `BusinessDetailScreen.tsx` (loads by slug; "Message" when the listing takes chats and the viewer is not the owner; user content wrapped in `isolate()` so it starts on the app language's side). Business chats: `ChatContext.startBusinessChat`, a "Customers" chat filter in business mode, a storefront mark on owner-side rows, a "Customer · {business}" / "Business" subtitle and a notice bar instead of the composer when the business stopped taking messages. Verification: `screens/settings/BusinessVerificationScreen.tsx` (Settings stack `BusinessVerification {listingId}`, from My listings → Verification), `business/verificationState.ts` (tested), `pickPdf()` in `chat/pickMedia(.web).ts`. My listings also has the "Customers can message" switch. The old "Order assistant" was the real Gocha AI chat and is now named so (`chat/gochaAiChat.ts`, `isGochaAi`); `data/mock.ts` is gone.
  - **3-07:** photo manager `screens/businesses/BusinessPhotosScreen.tsx` (Settings stack route `BusinessPhotos {listingId}`, from My listings → Photos): rights statement `Checkbox` (new ui component), upload, "Choose from my website" (`components/business/WebsitePhotoPicker.tsx`, candidates grid, Google images greyed, https previews only, loaded from the owner's site on the owner's device), grid with cover badge, importing and failed states, per-photo sheet (cover, move earlier/later, delete). `components/business/BusinessPhotoGallery.tsx` on `BusinessDetailScreen` (strip + full-screen viewer). API and pure helpers: `business/photoApi.ts`.
  - **3-09:** catalog editor `screens/businesses/CatalogEditorScreen.tsx` (Settings stack route `BusinessCatalog {listingId}`, opened from Settings → Catalog in business mode and from My listings), `components/business/CatalogItemSheet.tsx`, `CatalogItemRow.tsx`, and the read-only `BusinessCatalogSection.tsx` on `BusinessDetailScreen`. Money: `business/catalogMoney.ts` (typed text ↔ integer minor units with string arithmetic; tests `__tests__/catalogMoney.test.ts`), form: `business/catalogDraft.ts`, API: `business/catalogApi.ts`. `ui/Stepper` takes an optional `step`.
  - **2-07:** `ui/Stepper` (adjustable a11y, -/+ `IconButton`s) and `ui/DateTimeField` (native: inline month grid with min date, 24-hour grid and 5-minute grid, locale names and first weekday; web twin `DateTimeField.web.tsx`: DOM `<input type=date|time>` with `colorScheme` from the theme). `GroupPostComposer` has a "Ride" kind (group only, opened from the chat ActionSheet): From/To, date, time, seats 1 to 8; `chat/rideDraft.ts` mirrors the server rules (date not before today on the local clock, max 120 chars) and maps 422 field errors back to fields (`rideServerErrors`). Web RTL: `i18n/DirectionScope.web.tsx` wraps the app in a `dir` View because react-native-web resolves `start`/`end` styles from `dir`, not from `I18nManager` (before this every logical padding was LTR in Arabic on web); the message FlatList keeps `dir="ltr"` so bubbles stay put. Web scroll: `ChatDetailScreen.scrollToNewest` scrolls to measured content height minus viewport (FlatList `scrollToEnd` stopped short with variable rows); mark-read logic untouched.
  - **2-03 batch C (restyled):** chat list (`ChatsScreen`, `ChatListItem`, `SwipeableRow`, `ChatFilterBar`, `GlobalSearchResults`, `SearchField`), chat detail (`ChatDetailScreen` header and search, `MessageBubble`, voice player and its web twin, `FileAttachment`, `TypingIndicator`, `VoiceTranscriptView`, `ChatComposer`, `VoiceRecorderBar`, `ActionSheet`, emoji / sticker / duration pickers, `GroupPostComposer` on ui `Sheet`), `MainTabBar`, header menus (`HeaderOverflowMenu`, `DropdownMenu`, `AnimatedHamburgerMenu`), `ChatLockScreen` (on `SettingsPage`). Brand text and icons use `primaryText` everywhere in chats, groups, broadcasts, `GroupCallBanner` and `MyBusinessListingsScreen` (dark mode fix). Chat list header: large "Chats" title, account logo, status button, a compose icon that opens the new chat / group / broadcast menu. Chat detail: per-day date separators (Today, Yesterday, date), repeated sender names hidden in a run, reply quote shows the replied sender, `ellipsis-vertical` options menu. Handlers, gestures and `ChatContext` are unchanged. `StructuredCard` internals and call screens are not part of batch C.
- **i18n:**
  - Usage: `const { t } = useLanguage(); t('tabs.chats')`.
  - Keys are the `StringKey` union in `src/i18n/strings.ts`. Add a new key to the union and to every language map. 31 languages are listed in `languages.ts`, with RTL support.
  - 2-03 keys live outside `strings.ts` so batches do not collide; `translate()` checks `src/i18n/settingsStrings.ts` (batch A: settings, profile card, status admin, bootstrap, shared `common.*`; one entry per key with 8 languages) first, then `src/i18n/screenStrings.ts` (batch B: auth, onboarding, consent, Discover, business, Catch Up; one map per language, missing keys fall back to English), then `src/i18n/chatStrings.ts` (batch C: `chats.*`, `chat.*`, `chatLock.*`; one entry per key with 8 languages), then `src/i18n/businessStrings.ts` (3-01..3-03: `business.*`, `verification.*`, same shape), then `src/i18n/catalogStrings.ts` (3-09: `catalog.*`, same shape), then `src/i18n/photoStrings.ts` (3-07: `photos.*`, same shape). A key lives in only one of them. Translated in 2-07: disappearing-message labels and durations (`chat.duration.*`, `chat.disappearing.*`; helpers take an optional `t`, English default), `statusExpiresLabel` (`status.expired`, `status.expiresIn`) and `MyBusinessListingsScreen` (`myListings.*`). Still English: `DurationPickerSheet` preset labels. The consent legal text (`consent.rulesBody`, `consent.aiBody`, `consent.agree`, `consent.allowAi`) is English in every language until the owner approves translations.
  - `useLanguage()` outside `LanguageProvider` returns English (isolated tests) instead of throwing.
  - Screens not yet restyled still hard-code English.

### Feature status (what is real vs mock)
| Area | Status |
|---|---|
| Email OTP, review login, onboarding, consent, multi-account, delete account | Real |
| Phone sign-in | Web only (native is 1A-21, not built) |
| DM, group and broadcast text chat, receipts, typing, delete, translation | Real (socket when the server publishes one, polling otherwise) |
| Images in chat | Real on web, iOS and Android (native picking since 1A-12) |
| Voice notes and files in chat | Real on all three. Uploaded with progress; a failed upload stays in the chat with "Try again" (`ChatContext.deliverUpload`, `retryMessage`). Browser WebM voice notes are converted to `.m4a` when `ffmpeg` is on the server |
| Voice-note transcripts (2-08) | Built, off (`GOCHA_TRANSCRIPTION_ENABLED=false`). "Transcribing…" then a collapsible "Show transcript" under the player (`components/chat/VoiceTranscriptView.tsx`, state mapping `src/chat/voiceTranscript.ts`), translated when the viewer reads another language. Never run against the real OpenAI API |
| Chat media URLs | Signed and short-lived (1A-16); existing files move to the private disk only after `gocha:media-make-private` runs on the server |
| Offer, poll and RSVP group posts | Real |
| Community ride group post (2-06, 2-07) | Real: server rules, structured card and composer (group chats) |
| Catch Up | Real |
| Gocha AI chat | Real, stateless (`chat/gochaAiChat.ts`; it used to be called "Order assistant") |
| Statuses | Real |
| Profile cards, public `/c/{slug}` | Real |
| Global search | Real (SQL `LIKE` on text) |
| Around Me groups, join requests | Real; shows an empty state (or an error with retry) when the API returns none |
| Discover → Businesses list and detail | Real (3-01): approved listings, server-side search, category filter and paging |
| Business owner listing flow (create, Google import, submit) and admin approve | Real |
| Chatting with a business | Real (3-02): owner-only business chats, server rules, "Customers" inbox filter. No staff accounts |
| Verification document upload and review | Real upload UI (3-03, photo or PDF, status, re-upload after rejection). The admin review screen does not show the document yet (3-17) |
| Settings privacy and notification toggles | Read receipts and notification preferences saved (`/api/me/settings`); read receipts enforced by the server. Notification toggles stay web-only until the push client ships (1A-10). "Last seen" is local and web-only: there is no last-seen feature |
| Calls | Server side built and off (`GOCHA_CALLS_ENABLED=false`, 1B-02). 1:1 call client and screens built (1B-05), hidden while `calls.enabled` is false. Group calls (1B-06) and the call history tab (1B-08) built, same switch; no ringing push. End-to-end media encryption built and off (`GOCHA_CALLS_E2EE=false`, 1B-07) |
| Realtime | Built (server and client). Off in production until the 1A-02 runtime runs and `/api/meta` publishes a socket address; until then the apps poll |
| Push notifications | Server side built and off (`GOCHA_PUSH_ENABLED=false`). Client part A built (device id, registration seam with no provider, in-app banner, chat links). Part B (FCM SDK, permission prompt, Android channels, badge, tap handling) waits for the Firebase project and APNs key |
| Business catalog (3-09) | Real: owner editor (products, services, options, photos, stock, availability, order) and the public catalog section. Shown on the real business page |
| Business photos (3-07) | Real: upload with rights statement, cover, order, public gallery. Import from the owner's website built, needs the website reader switch and its worker (both off in production). Not tried on a real phone or real websites |
| Orders, reservations | Backend built (3-10): state machines, stock and slot locks, expiry, API. No screens (3-11, 3-12) |
| Payments | Not built (3-14). Nothing can mark an order paid in production |

### Admin panel
The web admin is server-side at `/admin` (3-16, section 2 "Web admin"); it is not part of this app bundle and the app has no `/admin` screen. In the app, `screens/settings/AdminReviewScreen.tsx` (Settings → Admin review, shown when `user.isAdmin`) uses the `/api/admin/*` routes for reports, business listings and verifications. Admins are set with `php artisan gocha:admin {email}` (add `--revoke` to remove); it sets `users.is_admin` and exits non-zero for an unknown email. This screen stays until the owner says remove it.

### Tests and type checking
- **Jest:** 66 suites in `__tests__/` (549 tests passing at the last run). Run with `npm test` or `npx jest __tests__/x.test.ts`. Core-logic suites added in 1A: `tokenRotation`, `secureTokenStorage`, `accountScopedState`, `messageStore`, `chatCatchUp`, `realtimeSessionSafety`, `deviceId`, `messageBanner`, `chatLink`; in 1B: `callState`, `callEngine`, `callGroup`, `callHistory`, `callE2ee`.
- **jest.config.js:** RN preset, Ionicons and AsyncStorage mocked.
- **Type check:** `npm run typecheck:baseline` fails if `tsc` errors rise above `tsc-baseline.txt` (6 now; 199 before the 1A-01 tsconfig fix, 49 after it, 39 after the 1A-24 fixes, 23 after 2-03 batch A, 19 after batch B merged on top, 6 after batch C). CI runs it. Lower the number when you fix errors; never raise it. See the app README.
- **`npm run lint`** no longer lints build output (`.eslintignore`); a few real lint errors remain and lint is not in CI yet.
- **CI:** `.github/workflows/ci.yml` runs `php artisan test`, Jest and the tsc baseline on every PR and on pushes to `main` and `phase/**`. It never deploys.

### Build and run
- **Web:**
  - `npm run web`: Vite on port 5173, proxying `/api` and `/sanctum` to `http://127.0.0.1:8000`.
  - `npm run build:web` outputs to `web/dist`.
- **Native:** `npm start`, `npm run android`, `npm run ios` (open `ios/GochaApp.xcworkspace`, pod install).
- **Aliases** (Vite and Metro): `react-native` → `react-native-web` (web only), an `expo-font` stub, Ionicons → `src/components/Ionicons.tsx`, `fonts.ts` → `fonts.web.ts`.
- **Local API:** from `app_gocha/`, run `cp .env.example .env && php artisan key:generate && php artisan serve`.

## 4. Deploy and operations
- **Backend (manual):** `GOCHA_SSH_KEY=/path ./scripts/deploy-to-contabo.sh`. The script:
  1. pulls secrets from Infisical (`scripts/infisical-pull.sh`) and merges them into the server `.env`;
  2. rsyncs `app_gocha/` to `/var/www/html/gocha`;
  3. runs `composer install --no-dev`, then `migrate --force` (inside `artisan down`/`up` only when `migrate:status` shows a pending migration; a trap always brings the API back), `storage:link`, `gocha:sync-review-login-user`, `config:cache` and `route:cache`;
  4. installs Gocha's own cron line for `schedule:run` (a Rydit cron line no longer counts as present);
  5. ends with `queue:restart` and `reverb:restart` when the `gocha-queue` / `gocha-reverb` supervisor programs exist (otherwise prints `skipped`);
  6. runs `scripts/deploy-web-preview-to-contabo.sh`, which builds the web app and rsyncs `web/dist` to `/var/www/html/gocha/public/`.
  - **Staging:** `GOCHA_DEPLOY_TARGET=staging` deploys `origin/phase/1a` (or `GOCHA_DEPLOY_BRANCH`) to `/var/www/html/gocha-staging`, https://staging.app.gocha.ai/. It refuses a directory without `APP_ENV=staging`, forces mail, push and provider keys off, and installs no cron.
- **CI:**
  - `.github/workflows/ci.yml` (1A-01): `php artisan test`, Jest and the tsc baseline on every PR (any base branch) and on pushes to `main` and `phase/**`. No secrets, never deploys.
  - `.github/workflows/deploy-web-contabo.yml` deploys the **web app only** on pushes to `main` that touch `mobile/gocha-app/**`, then smoke-checks `/` and `/api/health`. CI never deploys the API. This is why phase work merges into `phase/1a`, not `main` (section 1).
  - `deploy-web-preview.yml` publishes a `gh-pages` preview only.
- **Server:** nginx templates are in `deploy/nginx/`. Root is `public/`; `/api`, `/sanctum` and (3-16) `/admin` go to `index.php`; everything else falls back to the SPA `index.html` (no-cache). The `/admin` block is in the template and the staging script but **not yet on the server** (`docs/ops/admin.md`); until it is added, `/admin` shows the app shell. php8.3-fpm, Let's Encrypt, `client_max_body_size 100M`.
- **Server runtime scripts (1A-02, not yet run on the server).** Runbook: `docs/ops/server-runtime.md`. `scripts/server/*.sh` run on the server as root, are dry-run unless `--apply`, are idempotent, back up every file they change, and never touch Rydit's files, programs, cron or ports.
  - `inspect.sh` (read-only inventory), `provision-runtime.sh` (packages incl. Redis, supervisor and ffmpeg; Redis databases 4/5 with Gocha prefixes; `gocha-queue`, `gocha-website-reader` (one process, queue `website-reader`) and `gocha-reverb` on `127.0.0.1:8091` under supervisor; upload limits 20M/25M in `public/.user.ini`; missing `.env` keys; cron; the `/ws/` nginx proxy), `provision-staging.sh` (port 8092, Redis 6/7, `gocha-staging-*`), `staging-refresh-db.sh` (copies production data into staging after a typed confirmation).
  - The `/ws/` proxy forwards only `/ws/app/...` to Reverb; `/apps/*` (Reverb's publish API) is never public.
  - The scripts never change `QUEUE_CONNECTION` or `BROADCAST_DRIVER`: that is a manual runbook step, queue first.
- **Encryption at rest (1A-19, prepared, not run).** `docs/ops/encryption-at-rest.md`: `scripts/server/encrypt-backups.sh` (nightly `age`-encrypted backups of Gocha's database and `storage/app/private`) and `scripts/server/enable-db-encryption.sh` (MariaDB table encryption for Gocha's tables only; needs one MariaDB restart, which drops Rydit's connections). Both need owner decisions before they run.
- **Runtime today (production):**
  - `QUEUE_CONNECTION=sync`, so there is no queue worker. `BROADCAST_DRIVER=null`, `GOCHA_PUSH_ENABLED=false`.
  - The scheduler needs the cron line. Scheduled: `gocha:catch-up-generate` (5 min), `gocha:catch-up-watchdog` (10 min), `gocha:status-prune` (hourly), `sanctum:prune-expired --hours=24` and `gocha:device-tokens-prune` (daily), `gocha:orders-expire` (every minute, 3-10).
  - Avatars, statuses, profile cards and business photos (logo, cover, and the 3-07 gallery under `business-photos/`) go to the `public` disk and need `storage:link` and a correct `APP_URL`. Every image upload is validated with `App\Rules\SniffedUpload::image()` (never the bare `image` rule, which accepts SVG); the only SVGs on the public disk are the server-generated default avatars (`CharacterAvatarService`, built from a hash only). nginx serves `/storage/` with a sandbox CSP and downloads `.svg`/`.html` (`deploy/nginx/app.gocha.ai.conf.template`, `docs/ops/security-hotfix-svg.md`). Chat media, offer images and verification documents go to the `private` disk (1A-16); their signed URLs also use `APP_URL` outside a request.
  - Business photos (3-07) need PHP `gd` with JPEG, PNG and WebP support (`inspect.sh` lists `gd`; WebP support not checked on the server).
  - Voice transcoding needs `ffmpeg` and `proc_open`; uploads need PHP `upload_max_filesize` >= 20M and `post_max_size` >= 25M. Not yet checked on the server (`inspect.sh` reports them).
- **Phase 1A rollout state.** Merged on `phase/1a`, not live until these steps (each one documented):
  | Part | Needs before it works in production |
  |---|---|
  | Realtime | 1A-02 runtime applied, `QUEUE_CONNECTION=redis` and `gocha:queue-ping` passing, then `BROADCAST_DRIVER=reverb`, then `REVERB_CLIENT_HOST` (server-runtime.md section 6). Until then `/api/meta` says `realtime: null` and the apps poll |
  | Push | Firebase project, APNs key, the 1A-10 client, the queue worker, then `GOCHA_PUSH_ENABLED=true` with driver `fcm` (`docs/design/push.md`) |
  | Transcription | Queue worker, `OPENAI_API_KEY`, privacy policy names OpenAI for voice audio, then `GOCHA_TRANSCRIPTION_ENABLED=true` (`docs/design/transcription.md` section 7) |
  | Private media | New uploads are private as soon as the code deploys. Existing files: `gocha:media-make-private`, then `--delete-public` a week later (`docs/ops/private-media.md`) |
  | Google photos cleanup | `gocha:purge-google-import-photos --dry-run`, then without `--dry-run`, once after deploy |
  | Data migrations | Message sequences, token rotation columns, chat flags, settings columns, push tokens, Google reviews cleared. Rehearse on staging with a production copy first (PLAN release gate) |
  | Encryption at rest | Owner decisions, then the 1A-19 scripts |
- **Artisan commands** (`app/Console/Commands`). Older: `gocha:catch-up-generate`, `gocha:catch-up-watchdog`, `gocha:status-prune`, `gocha:sync-review-login-user`, `gocha:provision-user`. Added in 1A:
  - `gocha:admin {email} [--revoke]`: grant or remove `users.is_admin` (the API flag). `--revoke` also turns off the person's web admin sign-in (role `admin`).
  - Web admin (3-16): `gocha:admin-create {email} [--role=admin|support]` (asks for the password, never an argument; on an existing sign-in resets password and role), `gocha:admin-reset-2fa {email}`, `gocha:admin-disable {email} [--enable]`. Each writes an audit row.
  - `gocha:queue-ping [--wait=15]`: proves a queue worker runs (`queue_ping=ok`); fails on a `sync` queue.
  - `gocha:messages-resequence [--dry-run] [--conversation=]`: numbers messages stored without a sequence (after a code rollback).
  - `gocha:media-make-private [--dry-run] [--delete-public]`: copies chat media, offer images and verification documents to the private disk (SHA-256 checked), then deletes the public copies.
  - `gocha:purge-google-import-photos [--dry-run]`: removes listing logos/covers copied from Google, then `business-imports/`.
  - `gocha:device-tokens-prune`: daily, removes unused switch successors.
- **Env keys added in 1A** (names only; defaults and comments in `app_gocha/.env.example`):
  - Realtime: `BROADCAST_DRIVER` (now `null` by default), `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME`, `REVERB_SERVER_HOST`, `REVERB_SERVER_PORT`, `REVERB_ALLOWED_ORIGINS`, `REVERB_CLIENT_HOST`, `REVERB_CLIENT_PORT`, `REVERB_CLIENT_SCHEME`, `REVERB_CLIENT_PATH`, plus Redis `REDIS_DB`, `REDIS_CACHE_DB`, `REDIS_PREFIX`, `CACHE_PREFIX` on the shared server.
  - Tokens: `GOCHA_TOKEN_ROTATION_ENABLED`, `GOCHA_SWITCH_REQUIRES_DEVICE_TOKEN`.
  - Media: `GOCHA_MEDIA_URL_TTL_MINUTES`, `GOCHA_VOICE_TRANSCODE`, `GOCHA_FFMPEG_PATH`.
  - Business photos (3-07): `GOCHA_BUSINESS_PHOTOS_MAX`, `GOCHA_BUSINESS_PHOTOS_IMPORT_PER_BUSINESS_PER_HOUR|_PER_USER_PER_HOUR|_GLOBAL_PER_HOUR`.
  - Transcription: `GOCHA_TRANSCRIPTION_ENABLED` (false), `GOCHA_TRANSCRIPTION_MODEL`, `GOCHA_TRANSCRIPTION_HOURLY_BUDGET`, `GOCHA_TRANSCRIPTION_DAILY_SECONDS`.
  - Web admin (3-16, all optional): `ADMIN_PANEL_ENABLED`, `ADMIN_SESSION_SECURE`, `ADMIN_IDLE_MINUTES`, `ADMIN_SESSION_MAX_MINUTES`, `ADMIN_LOGIN_MAX_ATTEMPTS`, `ADMIN_LOGIN_LOCKOUT_MINUTES`, `ADMIN_TOTP_ISSUER`, `ADMIN_SESSION_COOKIE`.
  - Push: `GOCHA_PUSH_ENABLED`, `GOCHA_PUSH_DRIVER`, `GOCHA_PUSH_PRODUCTION_HOST`, `FIREBASE_SERVICE_ACCOUNT_JSON`.
- **Secrets** live only in Infisical (project `gocha`, env `prod`). Names: `OPENAI_API_KEY`, `GOOGLE_PLACES_API_KEY`, `FIREBASE_WEB_API_KEY`, `FIREBASE_PROJECT_ID`, `FIREBASE_AUTH_DOMAIN`, `FIREBASE_APP_ID`, `GOCHA_REVIEW_LOGIN_EMAIL`, `GOCHA_REVIEW_LOGIN_PASSWORD`, `GOCHA_REVIEW_LOGIN_NAME`, `RESEND_*`, `CONTABO_PRIVATE_SSH_KEY`, `GOCHA_ANDROID_KEYSTORE*`, `GOCHA_PLAY_SERVICE_ACCOUNT_JSON`. To add when 1A goes live: `REVERB_APP_KEY` and `REVERB_APP_SECRET` (generated by `provision-runtime.sh` or passed in, then stored in Infisical; never Rydit's), and `FIREBASE_SERVICE_ACCOUNT_JSON` when push is turned on. The deploy script does not inject these yet; they are set in the server `.env` by the runbook. Never commit secrets. The gitignored `info.txt` holds keystore credentials: never copy from it.
- **Post-deploy smoke checks** (README "Smoke checks"; required before reporting done):
  - `/api/health` returns 200 with `status: ok`.
  - `/api/version` matches the HEAD SHA.
  - `/` returns 200.
  - `/api/meta` returns 200 (`realtime` is `null` until the socket address is published).
  - The protected endpoints return 401 `UNAUTHENTICATED` when logged out.
  - An unsigned `/api/media/...` request returns 403 `FORBIDDEN`.
  - `/c/{slug}` returns the shell.
  - Once the runtime exists: the README "Realtime and queue" checks (`scripts/smoke-realtime.sh`, `gocha:queue-ping`, supervisor status).

## 5. Mobile release
- **Version bump** (update all of these together):
  - `package.json` `version`
  - `store/version.json` (`marketingVersion`, `androidVersionCode`, `iosBuildNumber`)
  - `android/app/build.gradle` (`versionCode`, `versionName`)
  - `ios/GochaApp.xcodeproj/project.pbxproj` (`MARKETING_VERSION`, `CURRENT_PROJECT_VERSION`, 2 places each)
  - `app.json` still says 1.0.0 and is not the source of truth.
  - The Android versionCode must increase for every Play upload, and the iOS build number for every App Store upload.
- **Android:** `npm run android:bundle` (`scripts/build-android-release.sh`) produces the AAB. The keystore comes from `GOCHA_ANDROID_KEYSTORE*` or `android/keystore.properties`, alias `gocha-upload`. `build.gradle` reads the env vars first, then `android/keystore.properties`. A release build with neither fails with "Release signing is not set up" (`verifyReleaseSigning`); there is no debug-key fallback (1A-22).
- **Fastlane lanes:** `bundle`, `upload_internal`, `build`, `ios release`.
- **Store screenshots (2-04):** `npm run capture:store-screenshots` shoots the six store screens in four sizes from the local web build against a local API seeded by `database/seeders/StoreScreenshotSeeder.php` (refuses outside `local`/`testing`, fictional people at `@example.com`, not called by `DatabaseSeeder`), and draws the Play feature graphic. Steps in `store/README.md` → Screenshots. `MainTabBar` buttons carry `testID=tab-<route>` for it. Chat-list row times are worked out at render by `chatListDateLabel` (`chat/chatListPresentation.ts`): today's activity shows the clock time, older the date, a draft its edit time, the Gocha AI row its fixed label; before this every row showed a date, even for today.
- **Store metadata and privacy drafts:** `store/` (see `store/README.md`). Keep `ios/GochaApp/PrivacyInfo.xcprivacy` and the store answer sheets (`store/privacy/app-privacy-details.md`, `store/privacy/data-safety-questionnaire.md`) in line with what the app actually collects. Each sheet has a table of answers that change when push, native phone sign-in, calls or AI transcription ship.

## 6. Protected behaviour (do not regress)
- **Calls in the stores (1B-09):** `store/calls-declarations.md` lists what 1B-03/1B-04 add (iOS `voip` and `audio` background modes; Android `phoneCall` foreground service with `FOREGROUND_SERVICE_PHONE_CALL`, `MANAGE_OWN_CALLS`, `USE_FULL_SCREEN_INTENT`, `POST_NOTIFICATIONS`, then `microphone`/`camera` types after answering), the Play foreground service and full-screen intent declaration text, App Review notes for calls (needs a second review account) and the owner's console steps. None of these are in the native config yet: they ship with the code that uses them. Export compliance: since 1B-05 the iOS build links WebRTC (own DTLS-SRTP crypto, not Apple's), so `ITSAppUsesNonExemptEncryption=false` must be re-decided by the owner before the next upload from `phase/1b`. Both privacy sheets have a "Calls" section: live media not stored, call records kept, the install id stored (Device ID), LiveKit Cloud as processor (pending), and no end-to-end encryption claim: it is built (1B-07) but off, and even when on the wording must stay "encrypted", never "only participants can read it". iOS permission strings are English only (no `InfoPlist.strings`).
- **Google Play and App Store review login:**
  - Typing `google-review@gocha.ai` (or `meta.auth.reviewLoginEmail`) on Sign in or Create account must show a password field and skip OTP, on web and native.
  - Frontend: `src/auth/reviewLogin.ts`. API: `POST /api/auth/review/login`.
  - Tests that must not be weakened: `__tests__/reviewLoginField.test.ts` and `app_gocha/tests/Feature/AuthReviewLoginTest.php`.
- **Session stability** (`.cursor/rules/auth-session-stability.mdc`):
  - Clear the session only on a confirmed 401, 419, `UNAUTHENTICATED` or `CSRF_MISMATCH` from `/api/me`, or on explicit sign-out. Never on 429, 5xx or network errors.
  - Search and conversation calls must never sign the user out.
  - Token rotation, the realtime socket (channel auth included), push and secure-storage failures must never sign the user out (tests: `tokenRotation`, `secureTokenStorage`, `realtimeSessionSafety`, `DeviceTokenLifecycleTest`).
- **Web admin security (3-16):**
  - Every page except the five sign-in routes is in `admin.panel` and names an `admin.can` permission. Never add the app's `StartSession` or `VerifyCsrfToken` to `/admin`, never set an `XSRF-TOKEN` cookie there (it would sign the app's web user out), never call `Auth::shouldUse('admin')`.
  - `admin_audit_log` is insert only. No update, delete or retention job.
  - `EnsureAdmin` / `users.is_admin` stay the `/api/admin/*` gate.
  - Tests that must not be weakened: `tests/Feature/Admin/*` (the mutation list is in `docs/design/admin.md` section 8).
- **Store-compliance features:** account deletion, block and report, the AI consent screen and terms acceptance (covered by `__tests__/appStoreCompliance.test.tsx`).
- **Web/mobile parity** (`.cursor/rules/web-mobile-parity.mdc`): every feature must behave the same on app.gocha.ai and native. Use `.web.tsx` only for DOM mechanics, and never use `Platform.OS==='web'` to skip a feature, except for the existing documented flags.
- **Removing shipped behaviour:** don't, unless the owner asks.

## 7. Known risks and tech debt
- **Security:**
  - **Stored XSS through uploaded SVG (live until deployed, PR #99 review).** Laravel's `image` rule accepts SVG; avatars, profile card photos, statuses and business covers/logos were stored as uploaded on the public disk and served from `/storage/...` on app.gocha.ai, so an SVG with a script, opened directly, ran on the app's origin. Fixed in code by `App\Rules\SniffedUpload::image()` on every upload path (explicit `mimes` list plus a file-signature check; `SvgUploadRefusedTest`). Server mitigation (nginx `/storage/` block with `nosniff`, a sandbox CSP and `Content-Disposition: attachment` for `.svg`/`.html`) and the `find` commands for files already stored: `docs/ops/security-hotfix-svg.md`. Not applied on the server yet.
  - Chat media and verification documents are private since 1A-16, but files uploaded before it stay readable at their old `/storage/...` URLs until the operator runs `gocha:media-make-private --delete-public` (`docs/ops/private-media.md`). Avatars, statuses, profile cards and business photos are still on the public disk by design.
  - Tokens held by web and by shipped builds (<= 1.0.1) still never expire; only new native builds get the 180-day idle expiry. Web tokens sit in localStorage.
  - Native tokens are in the Keychain / Keystore since 1A-17. iOS Keychain items survive an uninstall (a reinstall comes back signed in); a restore to a new phone needs a new sign-in; a lost Android Keystore key means that device signs in again. Going back from a new build to an older build signs the user out (the old build reads AsyncStorage).
  - `/auth/switch` needs the target account's device token (1A-18) unless the `GOCHA_SWITCH_REQUIRES_DEVICE_TOKEN` kill switch is off. `GET /auth/clear-session` still exists for shipped builds; cross-site browser requests are ignored.
  - Rolling the API code back past 1A-17 stops the token slide and signs new-build users out 180 days later: use the kill switch instead (`docs/design/auth-tokens.md` section 3).
  - Media files are stored in plain form on disk; signed URLs control access only. Database and backup encryption (1A-19) are prepared, not applied.
- **Operations:**
  - The Phase 1A migrations have not run on production MariaDB; rehearse on staging with a production copy. The production database engine and version, Rydit's Reverb port and the PHP upload limits are not verified.
  - Realtime and push depend on a queue worker; with a `sync` queue they stay off by design.
- **Policy:**
  - The privacy manifest and store answer sheets match the Phase 1A build (1A-22). They must be updated when push, native phone sign-in or calls ship; the tables in `mobile/gocha-app/store/privacy/` list the changes (calls: the "Calls" sections, 1B-09).
- **Scale:**
  - Cursor paging exists (1A-05), but shipped builds still call `GET messages` and `GET /conversations` with no params: the newest 200 messages and the whole list.
  - Chat list, message list and send run a fixed number of queries whatever the number of chats, members or messages (checked in 1A-24; `ConversationListPreviewTest` guards the list). The first time an incoming text message is read, its detected language is saved once (`MessageTranslationService::rememberSource`), so the first load of old history writes one row per message.
- **Code:** the giant files (`client.ts`, `ChatContext.tsx` at about 2360 lines, `ChatDetailScreen.tsx` at 863, `StatusViewerScreen.tsx` at 680, `AuthContext.tsx`) have cross-cutting effects. Make small, targeted edits.
- **Stale docs:** parts of `PRODUCT_ROADMAP.md` and `PLATFORM_MAP.txt` are outdated (they still say "mock" or "no DB"). `docs/AUDIT.md` has the 2026-11 audit.

## 8. Workflow for any change
1. `git fetch`, then branch from the current phase branch (`origin/phase/1a` now; `feature/…`, `fix/…`, `docs/…`). Branch from `main` only for a hotfix the owner asked for.
2. Make the change on both the backend and the app when needed, keeping web/native parity (check the `.web` twins).
3. Run `php artisan test` (from `app_gocha/`), `npm test` and `npm run build:web` (from `mobile/gocha-app/`). Run `npm run typecheck:baseline` (tsc errors must not rise above the baseline). CI runs the same gate on the PR.
4. Commit, push and open a PR into the phase branch (`gh pr create --base phase/1a`), never `main`. The phase branch merges into `main` only at release.
5. Deploy only when asked: `scripts/deploy-to-contabo.sh`, then the README smoke checks.
6. Native changes need a version bump and a store build (section 5).

## 9. Rules files
- `.cursor/rules/rulebook.mdc`: follow the external playbook `nateadmin/personal-playbook` (`standards/`), finish deploys with the smoke checks, and end reports with a `Rulebook:` line.
- `.cursor/rules/web-mobile-parity.mdc`, `auth-session-stability.mdc`, `google-review-login.mdc`: summarized in section 6.
