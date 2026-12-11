# gocha (Gocha)

Gocha is a mobile-first super-app: messaging, AI Catch Up, local communities (Around Me), business commerce, and integrations (e.g. Rydit). See `PRODUCT_ROADMAP.md` for phased builds.

Development rules live in the personal-playbook skills (`ship-and-deploy`, `security`, `cloud-agent-sessions`) at `~/.cursor/skills/personal-playbook`.

## Repo layout

- `app_gocha/` — Laravel JSON API shell (health, version, error contract)
- `mobile/gocha-app/` — React Native app (Chats, Catch Up, Discover, Calls, Settings)
- `scripts/` — Infisical pull and Contabo deploy helpers
- `deploy/nginx/app.gocha.ai.conf.template` — nginx vhost for the app host
- Web admin at `/admin` (staff sign-in with 2FA, roles, audit log): `docs/design/admin.md`, server steps in `docs/ops/admin.md`
- `PLATFORM_MAP.txt` — server and stack map

Production app hostname: `app.gocha.ai` (nginx + Let’s Encrypt on Contabo). Marketing site: `gocha.ai` (separate host).

## Live URLs

- API health: https://app.gocha.ai/api/health
- API version: https://app.gocha.ai/api/version
- Mobile web shell: https://app.gocha.ai/
- API meta: https://app.gocha.ai/api/meta

GitHub Actions publishes a preview build to the `gh-pages` branch only. That is not what serves https://app.gocha.ai/. The live web shell is static files on Contabo under `/var/www/html/gocha/public`, updated by `scripts/deploy-web-preview-to-contabo.sh` (also run automatically at the end of `scripts/deploy-to-contabo.sh` when `GOCHA_SSH_KEY` is set). First-time host setup: `GOCHA_SSH_KEY=/path/to/key ./scripts/setup-app-gocha-ai-host.sh`.

## Server (Contabo)

Host: Contabo VPS vmi2918811 (212.47.68.106). Shared with Rydit; see rydit repo `CONNECTION.txt` for stack notes (nginx, PHP 8.3 FPM, MariaDB).

Deploy target: `/var/www/html/gocha` (`app_gocha` contents at repo root on server).

SSH: key-only via Infisical secret `CONTABO_PRIVATE_SSH_KEY` (user `root` today; migrate to a deploy user per the `security` skill edge-protection clause when gocha app deploys).

## Infisical

Project: `gocha` (id `e8bb8347-d16d-4614-930a-94912a2b354e`). Environments: Development, Staging, Production.

Production secrets (names only): `CONTABO_PRIVATE_SSH_KEY`, `CONTABO_PUBLIC_SSH_KEY`, `RESEND_API_KEY`, `OPEN_AI_API_KEY`, `GOOGLE_PLACES_API_KEY`, `FIREBASE_WEB_API_KEY`, `FIREBASE_PROJECT_ID`, `FIREBASE_AUTH_DOMAIN`, `FIREBASE_APP_ID`, `SERVER_HOST`, `SERVER_APP_PATH`, `SERVER_SSH_USER`.

Laravel reads the OpenAI key as `OPENAI_API_KEY` (also accepts `OPEN_AI_API_KEY`), Places as `GOOGLE_PLACES_API_KEY`, and Firebase Phone Auth as `FIREBASE_WEB_API_KEY` plus `FIREBASE_PROJECT_ID` (`FIREBASE_AUTH_DOMAIN` and `FIREBASE_APP_ID` optional). Deploy injects those Infisical values into the server `.env` without printing them. Places and Firebase Identity Toolkit calls go out over IPv4 so an API-key IP restriction of `212.47.68.106` matches. The host also has IPv6 `2a02:c207:2291:8811::1` if a Google key is left on dual-stack.

Sign-up and sign-in accept email or phone as the primary channel. The other contact is optional and is added only after a verification code. Phone SMS is sent by the Firebase JS SDK in the browser (`signInWithPhoneNumber`). The API only checks signup/signin rules, then verifies the Firebase ID token with Identity Toolkit `accounts:lookup`. `GET /api/meta` sets `account.phoneSignInEnabled` when the Firebase key is present, and includes the public Firebase web config the client needs. That web API key is a public Firebase client identifier, stored in Infisical as the source of truth. The Firebase project must be on Blaze for live SMS.

Google Play / store review login: set `GOCHA_REVIEW_LOGIN_EMAIL` and `GOCHA_REVIEW_LOGIN_PASSWORD` in Infisical (Production). After deploy, run `php artisan gocha:sync-review-login-user` on the server. Reviewers type that email on Sign in or Create account; a password field appears and OTP is skipped. Give Google the same credentials in Play Console app access notes.

## Catch Up pipeline

- Lock domain: `catch-up-generate`. Schedules: `gocha:catch-up-generate` every 5 minutes, `gocha:catch-up-watchdog` every 10 minutes. Both use the same lock for generate. Server crontab runs `php artisan schedule:run` every minute.
- Model: `gpt-4o-mini`. Code loads messages by conversation id. The model only summarizes assembled transcript text and returns schema-checked JSON.
- Skip conversations with no messages, and skip a viewer/conversation pair when `source_message_id` still matches the latest message.
- Outbound HTTP: connect 5s, read 20s. Max run 240s (under the 5 minute interval). Max 40 OpenAI calls per run.
- Metering: baseline 40 calls/hour, budget 80 calls/hour. Spike alert at 1.5x baseline. Hard budget opens a circuit breaker until the hour ends.
- Heartbeat: `pipeline_heartbeats` row `catch-up-generate`. Staleness SLA: 20 minutes. Watchdog alerts after 3 consecutive `skipped_lock_held` skips or a stale heartbeat. Alerts go to nate@wefoundd.com via Resend.
- Client: `GET /api/catch-up` (Sanctum). Catch Up tab polls every 60 seconds, merges by id, no full-list spinner on poll. Catch Up has no realtime events; it always polls.

Poll answers: job every 5 minutes; client poll 60 seconds; no realtime events for Catch Up.

## Status updates

24-hour text, image, and video updates. Visible to the owner and DM contacts only. Settings > My status lists your updates so you can add, edit, or delete them. `PATCH /api/statuses/{id}` edits text, caption, or background. `POST /api/statuses/{id}` with a `media` file replaces a photo or video. Edit does not extend the 24-hour expiry. Tap the circular Chats logo to play every contact status (unseen first). A highlighted ring around the logo means there are unread status updates. Hold the logo for one second to switch accounts. Add from the compact + control or Settings. Hold a status to pause for as long as you hold; swipe up to message that person. Tap left for previous, tap right or wait for next.

Poll answers: the header status control refreshes your own status on tab focus and every 60 seconds while focused. Statuses have no realtime events; they always poll. The logo ring uses the same `GET /api/statuses` `{ mine, recent }` feed.

## Chat composer

Paste an image into the focused message field (Ctrl/Cmd+V or a screenshot). It attaches the same way as the paperclip image path. Images over 8MB are ignored so a text paste still goes through.

## Message languages

Each account has a language (Settings). Incoming text in direct chats and group chats is translated to that language by default. The sender still sees the original. Recipients can show the original. Translation is viewer-scoped: one group can have members in different languages and each person sees the thread in their own language.

Street-address fields (Around Me groups, business listings, profile card location, offer location, RSVP where) use Google Places suggestions. The user must pick a suggestion. The Places key stays on the server (`GOOGLE_PLACES_API_KEY`). `GET /api/places/autocomplete?query=` returns `{ predictions }`. `POST /api/places/details` `{ placeId, sessionToken? }` returns `{ place }` with formatted address, city, state, and coordinates. Around Me groups store `google_place_id`, `city`, `state`, `latitude`, and `longitude`.

Around Me Request to join sends `POST /api/groups/{id}/join-requests` (Sanctum). The owner gets an unread chat from the requester (`Requested to join {name}. Approve from Around Me.`). Approving (`POST /api/groups/{id}/join-requests/{membershipId}/approve`) adds the member, sends them an unread chat (`You are now a member of {name}.`), and if the group is linked to a group chat, posts a join line there. Decline uses the same path with `/decline`. Discover payloads include `membershipStatus` (`none` | `pending` | `member` | `owner`) when you are signed in.

`POST /api/conversations` with `{ type: "group", name, participantUserIds }` creates a group chat. New group Add people is a typeahead over people you already chat with (`GET /api/search` `contacts`, plus local DM names), not exact-name Discover search. `GET /api/conversations/{id}` returns one thread you belong to so the client can open a group that is not in the list yet. Messages use the same `GET`/`POST /api/conversations/{id}/messages` contract as DMs, including `text`, `originalText`, and `isTranslated`.

`POST /api/conversations` with `{ type: "broadcast", name, participantUserIds }` creates a send-only list for the owner. Recipients do not see the list. Sending a message copies it into a direct chat with each recipient. Replies stay on that private chat. Owners add/remove people with `POST /api/conversations/{id}/participants` `{ userId }` and `DELETE /api/conversations/{id}/participants/{userId}`.

Realtime and polling: when `GET /api/meta` publishes a socket address (`realtime` is not `null`), the app gets new, edited and deleted messages, list changes, typing and receipts over the socket (`docs/design/realtime.md`). Polling is the fallback and never goes away. Without a live socket: Chats list 8 seconds, open thread 4 seconds, typing 2 seconds. With a live socket: list 60 seconds, open thread 45 seconds, no typing poll. Production publishes no socket yet (`realtime: null`), so the apps poll.

## Group posts

Group chats can post offers, polls, and RSVPs. These are group-only. Offers can be claimed by a member or marked taken by the poster; the card updates to TAKEN for everyone. Polls are single or multi choice. RSVP is Going / Maybe / Can't go.

`POST /api/conversations/{id}/messages` with `type` `offer` | `poll` | `rsvp`. Offer required field: `title`. Poll required fields: `question` and at least two `options`. RSVP required field: `title`. Optional offer image is an `image` file (jpeg/png/webp/gif/heic, 8MB).

`POST /api/conversations/{id}/messages/{messageId}/act` with `{ action, choice? }`. Actions: `claim`, `unclaim`, `taken`, `release`, `vote`, `close`. Claim is idempotent for the same user. A second claimer gets `409 ALREADY_TAKEN`. Vote toggles the same choice off.

Message payloads include `post.offer`, `post.poll`, or `post.rsvp` plus `senderName`. Offers, polls, and RSVPs are not auto-translated.

Realtime and polling: post changes (claim, vote, close) arrive as `message.updated` over the socket when `/api/meta` publishes one. Otherwise the open thread's poll picks them up (4 seconds; 45 seconds while the socket is live).

## Account switcher unread badge

When more than one account is saved on the device, the Chats logo shows a notification circle if another (not visible) account has unread messages. The account menu marks those rows. The client polls `GET /api/inbox/unread` with each inactive account's device token and `credentials: omit` so the active session cookie is not sent and a 401 on a stale token cannot sign the current user out.

Poll answers: 30 seconds while the app is visible; refetch on focus. Only the active account has a socket, so inactive accounts always poll.

- `GET /api/inbox/unread` (Sanctum) → `{ unreadMessages, unreadConversations, hasUnread }`

Prune: `gocha:status-prune` hourly. Lock domain: Laravel `withoutOverlapping` mutex `gocha:status-prune` (10 minute expiry). No outbound HTTP. Max run is a short disk delete, well under the hourly interval.

Statuses are owner-managed from Settings > My status. Required on create: text for a text status; an image or video file for media (caption optional). Edit can change text, caption, background, or replace media. Edit does not extend the 24-hour expiry.

API (Sanctum session or bearer token):

- `GET /api/statuses` → `{ mine, recent }` author payloads with items
- `POST /api/statuses` JSON `{ text, backgroundColor? }` → `{ item }`
- `POST /api/statuses/media` multipart `type` (`image`|`video`), `media`, optional `text`, optional `durationMs` → `{ item }`
- `GET /api/statuses/users/{user}` → `{ userId, displayName, avatarUrl, items }`
- `POST /api/statuses/{id}/view` records a unique view
- `GET /api/statuses/{id}/viewers` owner only
- `PATCH /api/statuses/{id}` JSON `{ type?, text?, backgroundColor? }` owner only
- `POST /api/statuses/{id}` multipart `media` plus optional `type`, `text`, `durationMs` owner only (replace photo or video)
- `DELETE /api/statuses/{id}` owner only

Image max 8MB. Video max 20MB and 30 seconds. Max 30 active statuses per user. Media lives on the public disk under `statuses/{userId}/`.

Infisical API host: `https://app.infisical.com` (not `api.infisical.com`).

## Smoke checks

Agents: do not report a deploy job complete until every post-deploy URL below returns 2xx. See the `ship-and-deploy` skill.

### Pre-deploy

Production deploys come from `main`. Phase work merges into its phase branch first (task PRs use `--base phase/<n>`, `phase/3` now), and the phase branch merges into `main` only at release. Phase 3 release steps: `docs/ops/release-3-18.md`.

Run in order before push:

1. `git pull --ff-only origin main`
2. `cd app_gocha && php artisan test`
3. `cd mobile/gocha-app && npm test`

### Deploy

1. Push to `main`.
2. Export SSH key path and deploy API + web shell:
   `GOCHA_SSH_KEY=/path/to/key ./scripts/deploy-to-contabo.sh`
   (Web-only: `./scripts/deploy-web-preview-to-contabo.sh` with the same env var.)
   Rsync leaves live `storage/app`, logs, cache, sessions, and compiled views in place, then chowns `storage` and `bootstrap/cache` to `www-data` before artisan runs.
   If the `gocha-queue` and `gocha-reverb` supervisor programs exist, the deploy ends with `php artisan queue:restart` and `php artisan reverb:restart` (output `queue_restart=signalled`, `reverb_restart=signalled`). Without them it prints `skipped` and behaves as before.
   Staging: `GOCHA_DEPLOY_TARGET=staging GOCHA_SSH_KEY=/path/to/key ./scripts/deploy-to-contabo.sh` deploys `origin/phase/1a` (override with `GOCHA_DEPLOY_BRANCH`) to https://staging.app.gocha.ai/. Server setup and the order of work: `docs/ops/server-runtime.md`.
3. On server: confirm `php artisan route:list --path=api` shows health and version.
4. Confirm the web bundle changed: view source on https://app.gocha.ai/ and check the `assets/index-*.js` filename is not `index-CbZMhqcY.js` (stale).

Until `app.gocha.ai` is live, smoke the API on the server with a short-lived PHP built-in server:

```bash
cd /var/www/html/gocha && php artisan serve --host=127.0.0.1 --port=9080
curl -sS http://127.0.0.1:9080/api/health
curl -sS http://127.0.0.1:9080/api/version
```

After DNS + nginx for `app.gocha.ai`:

- GET `https://app.gocha.ai/api/health` → 200 JSON `status: ok`
- GET `https://app.gocha.ai/api/version` → 200, `version` equals `origin/main` HEAD after deploy
- GET `https://app.gocha.ai/` → 200 mobile web shell (HTML)
- GET `https://app.gocha.ai/api/profile-cards` as an authenticated session → 200 JSON `{ cards: [] }` or a card list (401 without a session is expected)
- GET `https://app.gocha.ai/api/c/{slug}` → 200 JSON `{ card: ... }` for a real share slug, or 404 JSON `NOT_FOUND` when the slug is unknown
- GET `https://app.gocha.ai/c/{slug}` → 200 mobile web shell (HTML) for a share page; Chat on that page requires a signed-in account
- GET `https://app.gocha.ai/api/catch-up` as an authenticated session → 200 JSON `{ briefing, generatedAt, attention, conversations }` (401 without a session is expected)
- POST `https://app.gocha.ai/api/businesses/import-google` without a session → 401 `UNAUTHENTICATED`
- GET `https://app.gocha.ai/api/businesses/mine` without a session → 401 `UNAUTHENTICATED` (must not 404; that route is not a public slug)
- GET `https://app.gocha.ai/api/meta` → 200 JSON, `account.phoneSignInEnabled` true after Firebase secrets are injected, `languages` includes `en` and `he`
- POST `https://app.gocha.ai/api/profile/language` without a session → 401 `UNAUTHENTICATED`
- GET `https://app.gocha.ai/api/statuses` without a session → 401 `UNAUTHENTICATED`
- PATCH `https://app.gocha.ai/api/statuses/1` without a session → 401 `UNAUTHENTICATED`
- GET `https://app.gocha.ai/api/search?q=ab` without a session → 401 `UNAUTHENTICATED`
- GET `https://app.gocha.ai/api/places/autocomplete?query=130` without a session → 401 `UNAUTHENTICATED`
- GET `https://app.gocha.ai/api/inbox/unread` without a session → 401 `UNAUTHENTICATED`
- GET `https://app.gocha.ai/api/conversations/1` without a session → 401 `UNAUTHENTICATED`
- POST `https://app.gocha.ai/api/conversations/1/messages/1/act` without a session → 401 `UNAUTHENTICATED`
- GET `https://app.gocha.ai/` login/sign-up → email or phone as primary, the other optional on profile setup
- GET `https://app.gocha.ai/api/meta` → `realtime` is `null` until the socket address is published (see "Realtime and queue")
- GET `https://app.gocha.ai/api/me/settings` without a session → 401 `UNAUTHENTICATED`
- POST `https://app.gocha.ai/api/auth/token/rotate` without a session → 401 `UNAUTHENTICATED`
- DELETE `https://app.gocha.ai/api/me/push-token` without a session → 401 `UNAUTHENTICATED`

### Private media (signed URLs)

Chat media, offer images and verification documents are served only from `/api/media/...` with a signed URL (`docs/ops/private-media.md`).

- GET `https://app.gocha.ai/api/media/conversation-media/1/smoke.jpg` (no `expires`/`signature`) → 403 JSON `FORBIDDEN`. Never 200, never 404.
- Signed in, open a chat that has a photo and take its `mediaUrl` from `GET /api/conversations/{id}/messages`: it is `https://app.gocha.ai/api/media/...?expires=...&signature=...`. GET it → 200 with `X-Content-Type-Options: nosniff` and `Cache-Control` containing `private`. The same URL with one character of `signature` changed → 403.
- After `gocha:media-make-private --delete-public`: an old `https://app.gocha.ai/storage/conversation-media/...` URL → 200 SPA shell (`text/html`), not the file.

### Phase 3: business, orders, payments, admin

Run after a deploy that includes `phase/3` (`docs/ops/release-3-18.md`). Defaults: payments, the website reader and AI extraction are off.

- GET `https://app.gocha.ai/api/meta` → 200 JSON with `payments: {enabled: false}` and `businessAi: {extraction: false, websiteReader: false}` until the owner switches them on (`businessAi` stays false while `QUEUE_CONNECTION=sync`)
- GET `https://app.gocha.ai/api/businesses` → 200 JSON `{listings, paging, categories}` (public, approved listings only)
- GET `https://app.gocha.ai/api/businesses/industries` → 200 JSON
- GET `https://app.gocha.ai/api/businesses/no-such-slug-smoke` → 404 JSON `NOT_FOUND`
- GET `https://app.gocha.ai/api/orders` without a session → 401 `UNAUTHENTICATED`
- GET `https://app.gocha.ai/api/reservations` without a session → 401 `UNAUTHENTICATED`
- GET `https://app.gocha.ai/api/businesses/mine/1/orders` without a session → 401 `UNAUTHENTICATED`
- POST `https://app.gocha.ai/api/orders/1/payment` without a session → 401 `UNAUTHENTICATED`
- POST `https://app.gocha.ai/api/webhooks/stripe/connect` with body `{}` and no `Stripe-Signature` → 400 JSON `WEBHOOK_SIGNATURE_INVALID` (same for `/platform`). Never 404, 419 or 500
- GET `https://app.gocha.ai/api/payments/onboarding/1/return` (no signature) → 403 JSON `FORBIDDEN`
- After the nginx `/admin` rule (`docs/ops/admin.md`): HEAD `https://app.gocha.ai/admin` → 302 to `/admin/login`; GET `/admin/login` → 200 with a `gocha_admin_session` cookie (`path=/admin; secure; httponly; samesite=strict`) and no `XSRF-TOKEN` cookie. Before the rule, `/admin` returns the app shell (200 HTML)
- After the nginx `/storage/` rule (`docs/ops/security-hotfix-svg.md`): any business photo URL from `GET /api/businesses/{slug}` (`listing.photos[].url`) → 200 `image/jpeg` with `X-Content-Type-Options: nosniff` and the sandbox `Content-Security-Policy`
- On the server: `crontab -l` contains Gocha's `schedule:run` line (`gocha:orders-expire` runs every minute; unpaid orders expire only with it)
- Signed in on https://app.gocha.ai/ with a test account: Discover → Businesses lists businesses, a business page opens, and Settings shows My business listings and Order history

### Realtime and queue

Run these once the server runtime exists (`docs/ops/server-runtime.md`). Use `staging.app.gocha.ai`, `/var/www/html/gocha-staging` and `gocha-staging-*` for staging.

- Websocket: `scripts/smoke-realtime.sh <REVERB_APP_KEY> app.gocha.ai` → `websocket=ok`. It opens `wss://app.gocha.ai/ws/app/<key>` and expects the Pusher `pusher:connection_established` frame. It also expects 404 from `/ws/apps/x/events`, `/ws/` and `/ws`: Reverb's publish API must not be public.
- Queue, on the server: `cd /var/www/html/gocha && runuser -u www-data -- php artisan gocha:queue-ping` → `queue_ping=ok connection=redis seconds=...`. It dispatches a job and waits for a worker to write its token to the cache. `reason=no_worker_queue` means `QUEUE_CONNECTION` is still `sync`; `reason=timeout` means no worker took the job.
- Programs, on the server: `supervisorctl status gocha-queue:* gocha-reverb:*` → all `RUNNING`, with an uptime shorter than the time since the deploy (they restarted on the new code).
- Hard gate: `BROADCAST_DRIVER=reverb` only while `gocha:queue-ping` passes. If the queue check fails, set `BROADCAST_DRIVER=null` and run `php artisan config:cache`.
- Apps switched on (after `REVERB_CLIENT_HOST` is set, `docs/ops/server-runtime.md` section 6): GET `https://app.gocha.ai/api/meta` → `realtime` is `{key, host: "app.gocha.ai", port: 443, scheme: "https", path: "/ws"}`, and `key` equals the key used for `smoke-realtime.sh`. The response must not contain `REVERB_APP_SECRET`. To switch the apps back to polling, empty `REVERB_CLIENT_HOST`, run `php artisan config:cache`, and check that `realtime` is `null` again.

### Log check

`journalctl -u nginx --since "2 min ago"` — no crash loop after reload.
