# Gocha: project knowledge for AI agents

Read this before changing code. It describes how the project is built today, the conventions to follow, and the traps that cause regressions.

Snapshot: 2026-12-10, app v1.0.1 (iOS build 1, Android versionCode 4). If code and this file disagree, trust the code, then update this file.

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
- Git: `origin` = github.com/nateadmin/gocha, default branch `main`.
- Branch names: `feature/`, `fix/`, `chore/`, `audit/`, or `cursor/<slug>`.
- Commit messages: imperative, sentence case, ending with a period.
- Rydit (rides) is our own separate project on the same server. Local repos: `~/Desktop/workspace/laravel/rydit-admin` (API, routes in `routes/*.php`, rider endpoints such as `get-quote` and `create_booking`, which use a bid model) and `~/Desktop/workspace/react-native-testing/rydit-regular`. No Gocha↔Rydit integration code exists yet.

## 2. Backend (`app_gocha/`)

### Layout and conventions
- **Controllers** live in `app/Http/Controllers/Api/*Controller.php`; admin controllers are in `Api/Admin/`. Controllers are fat: `ConversationController` is about 800 lines.
- **Validation** is inline with `$request->validate()`. There is no `app/Http/Requests` and no `app/Http/Resources`.
- **Payloads** are built by model methods (`toPayload`, `toAuthPayload`, `toSummaryPayload`, `toPublicPayload`, `toOwnerPayload`) or by private `toXPayload` methods in controllers.
- **Enum-like constants** are final classes with string constants and `all()` in `app/Support/` (not PHP enums). Examples: `MessageType`, `ConversationType`, `AppLanguage`, `BusinessListingStatus`, `GroupPrivacy`, `StatusType`, `VerificationStatus`, the `ProfileCard*` classes, `CorrelationId`.
- **Services** live in `app/Services/<Area>/XService.php`. Areas: Ai, Alerts, Auth, Business, CatchUp, Chat, GochaAi, Groups, Locale, Mail, Places, Profile, Safety, Status, Verification.
- **Config:**
  - `config/gocha.php`: auth/OTP limits, moderation, review_login, firebase, resend, google_places, openai (model, hourly budget), gocha_ai, catch_up, alerts, ai style rules.
  - `config/business.php`: the industry list, validated with `Rule::in`.
- **Exceptions:** `app/Exceptions/Handler.php` plus the domain exceptions `GroupPostException`, `OtpRequestException` and `OtpVerificationException`.

### JSON conventions
- **Response keys are camelCase** (`unreadCount`, `otherUserId`).
- **Request fields are mostly camelCase**, but some business fields are snake_case (`google_place_id`, `no_physical_address`). Check each endpoint.
- **Success responses** wrap the result under a resource key: `{message:{...}}` (201), `{conversations:[...]}`, `{ok:true}`. There is no global envelope.
- **Errors** have the shape `{code, message, correlationId, retryable, timestamp}`, plus `errors{}` on 422 and `retryAfterSeconds` on 429.
  - Codes: `UNAUTHENTICATED` 401, `FORBIDDEN` 403, `NOT_FOUND` 404, `CONFLICT` 409, `CSRF_MISMATCH` 419, `VALIDATION_ERROR` 422, `RATE_LIMITED` 429, `INTERNAL`.
  - The Handler **replaces the message text of generic HttpExceptions**. For a custom message, throw a domain exception or return `response()->json(['code'=>..,'message'=>..], status)`.
  - The 429 wording always mentions sign-in attempts.

### Routes (`routes/api.php`, `/api` prefix; `web.php` is empty)
The global `api` limiter allows 60 requests per minute per user or IP. Named limiters are defined in `app/Providers/RouteServiceProvider.php` (`api`, `otp-request`, `otp-verify`, `review-login`); others are inline `throttle:N,1`.

- **Public:**
  - `GET /health`, `GET /version` (reports `APP_BUILD_SHA`)
  - `GET /meta` (auth config, languages, the Firebase web config, whether review login is enabled)
  - `GET /groups/discover`, `GET /groups/search`
  - `GET /businesses`, `GET /businesses/industries`, `GET /businesses/{slug}`
  - `GET /c/{slug}` (public profile card)
- **Auth (outside sanctum):**
  - `POST /auth/otp/request`, `POST /auth/otp/verify`
  - `POST /auth/review/login`
  - `POST /auth/switch` (30/min)
  - `GET /auth/clear-session`, `POST /auth/logout`
- **`auth:sanctum` group:**
  - **Me and profile** (`ProfileController`):
    - `GET /me`
    - `POST /profile/{accept-terms,ai-consent,onboarding,update,contact,mode,language,username,avatar}`
    - `GET /users/search`
  - **Accounts:** `GET /accounts/linked`, `POST /accounts/link`, `POST /accounts/unlink`, `POST /auth/device-token`, `POST /account/delete` (5/min)
  - **Safety:** `GET|POST /blocks`, `DELETE /blocks/{user}`, `POST /reports` (20/min)
  - **Search and places:** `GET /search`, `GET /places/autocomplete`, `POST /places/details`
  - **Chat** (`ConversationController`):
    - `GET|POST /conversations`, `GET /inbox/unread`, `GET /conversations/{c}`
    - `GET|POST /{c}/messages`, `POST /{c}/messages/{m}/act`, `POST /{c}/messages/{m}/delete`
    - `GET|POST /{c}/typing` (POST is 120/min), `POST /{c}/read`
    - `POST /{c}/participants`, `DELETE /{c}/participants/{user}`
    - `PUT /{c}/preferences` (`ConversationPreferenceController`): the caller's own `muted`, `mutedUntil`, `hidden`, `locked`. Idempotent; refuses any PIN field.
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
  - **Verification:** `GET /verifications/mine`, `POST /verifications/user`, `POST /verifications/business/{id}`. Documents go to the private disk; `documentUrl` is `null` in these owner responses.
  - **Admin** (`prefix admin`, middleware `admin` = `EnsureAdmin`, which checks `users.is_admin` and otherwise returns 403 `FORBIDDEN`):
    - `GET /admin/reports`, `POST /admin/reports/{r}/resolve`
    - `GET /admin/business-listings`, `POST .../{id}/approve|reject`
    - `GET /admin/verifications`, `POST .../{id}/approve|reject`. Only these admin responses carry `documentUrl`, a signed link to the private document.
  - **Private media** (1A-16, `MediaController`, no auth header, middleware `signed:relative` + `throttle:media`, outside the `api` limit): `GET /api/media/{path}` for chat media and offer images, `GET /api/media/verification/{id}` for verification documents. A bad, changed or expired signature answers 403.

Route model binding is not scoped. Controllers must check membership and ownership themselves (`authorizeParticipant`, `authorizeOwner`, and that the message belongs to the conversation). Do the same in every new endpoint.

### Data model (`database/migrations`, dated 2026-08 to 2026-10; only `UserFactory` exists)
- **`users`:**
  - Columns: email (nullable), phone, username, language, avatar_path, profile_mode, business_chat_name, active_business_listing_id, primary_login_channel, user_verification_status.
  - Flags: `is_admin`, `discoverable`, `ai_features_enabled`, `ai_consent_decided_at`, `terms_accepted_at`.
  - `allowsAiProcessing()` is **the single AI consent gate**.
- **`conversations`:** type `dm|group|broadcast`, name, created_by_user_id, last_message_body/at/sender_user_id.
  - Its participants are in `conversation_participants` (`unread_count`, `last_read_at`).
- **`messages`:**
  - Columns: type, body, `metadata` (json), `delivered_at`, `read_at`, `deleted_at`.
  - `deleted_at` is set by hand; the model does not use SoftDeletes.
  - Related tables: `message_hides` (delete for me) and `message_responses` (`message_id`, `user_id`, `choice`; unique).
- **Groups:** `community_groups` (owner, linked conversation, `show_in_around_me`, place fields) and `community_group_memberships` (status pending/approved, role).
- **Businesses and verification:**
  - `business_listings`: owner/submitter/reviewer, slug, category, address, website, cover/logo paths, `google_place_id`, `google_reviews` (json, no longer written; nulled by migration and kept only for rollback), status `draft|pending_review|approved|rejected|unpublished`, `verification_status`, `chat_enabled`.
  - `verification_submissions`: ID documents.
- **Status:** `status_items` (expires_at) and `status_views`.
- **AI:** `catch_up_briefs` (summary, attention, plans, priority, source_message_id) and `pipeline_heartbeats`.
- **Profile cards:** `profile_cards` and `profile_card_accesses`.
- **Auth and safety:** `login_otps`, `personal_access_tokens`, `account_links`, `user_blocks`, `content_reports`.

### Message system
- **Types** (`MessageType`): `text`, `emoji`, `image`, `voice`, `file`, `offer`, `poll`, `rsvp`. The interactive ones are offer, poll and rsvp, and they are **group only** (`GROUP_ONLY` error in a DM).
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
  - Text for a message with no body (chat list preview, Catch Up, broadcast copies) comes from `Support/MessagePreview` ("Photo", "Voice message", the file name).
  - Text and emoji are limited to 4000 characters.
  - One transaction updates the conversation's last message and bumps the other participants' `unread_count`. Blocked users and broadcasts are skipped.
  - Broadcast sends are owner only, and `BroadcastDeliveryService` copies each message into every recipient's DM.
- **Interactive actions:**
  - `POST .../act` accepts `claim|unclaim|taken|release|vote|close`.
  - Every change must go through `GroupPostService::act`, which takes a row lock and runs `syncOfferStatus`.
  - Offer status (`available|taken`) and quantity live in `metadata.offer`.
  - Polls support `vote|multi` and an anonymous option. RSVP choices are `going|maybe|cant`.
  - The payload exposes `message.post` with viewer flags (`canClaim`, `canClose`, `canUnclaim`).
- **Message payload** (`toMessagePayload`): id (string), type, text, originalText, isTranslated, sourceLanguage, sentAt, senderUserId, senderName, isOutgoing, status (`sent|delivered|read`), post, plus mediaUrl, fileName and mimeType for image, voice and file. Voice and file add `fileSize` (bytes) and voice adds `durationSec`. Built in `MessagePayloadFactory`.
- **Receipts:**
  - `delivered_at` is set when messages are fetched; `POST /read` sets `read_at` and resets unread to zero.
  - There are no per-reader receipts in groups.
  - Read receipts off (`users.read_receipts_enabled`, 1A-11): `POST /read` still clears the reader's unread count but leaves `read_at` empty and tells senders only `delivered`. That user also sees `delivered` instead of `read` on their own messages and gets no `read` receipt events. Messages read while it was off show as read the next time the chat is opened with it on.
- **Account settings** (`GET|PUT /api/me/settings`, `AccountSettingsController`, 1A-11): `{settings: {privacy: {readReceipts, discoverable}, notifications: {messages, previews, sound}}}`. PUT takes any part; unknown keys are refused. `discoverable` is the same column `POST /profile/update` writes. The notification preferences are stored on `users.notify_messages|notify_previews|notify_sound` (default on) and read with `User::notificationPreferences()`; nothing sends pushes yet (1A-08). The app loads them in `context/AccountSettingsContext.tsx` and caches a copy per account in `accountScopedKv`.
- **Push, server side** (1A-08, `docs/design/push.md`): `device_push_tokens` holds one row per (device, account); `PUT|DELETE /api/me/push-token` (`PushTokenController`) registers and removes, and sign-out, account deletion and unlink remove rows too (device id in `deviceId` or `X-Gocha-Device-Id`). New messages queue `SendMessagePushes` from `ChatRealtime::sendCreated`; `MessagePushService` applies the audience and content rules (sender, blocks, mute, hidden/locked, notification preferences) and sends through `PushSender` (FCM HTTP v1, `log` or `null`). Off by default (`GOCHA_PUSH_ENABLED=false`); FCM is only used in production on `app.gocha.ai`, never on staging. The app does not register tokens yet (1A-10).
- **Deleting** (`MessageDeletionService`): `scope=me` hides the message for the viewer; `scope=everyone` is allowed for the sender only.
- **Typing:** a cache key with a 6-second TTL. The app polls it only while its socket is down; otherwise `typing` events carry it.
- **Translation** (`Locale/MessageTranslationService`):
  - Runs inside `toMessagePayload` for each viewer, through OpenAI.
  - Results are cached in `metadata.translations[lang]`.
  - Gated by consent, and limited to 8 remote calls per request (`TranslationBudget`).
- **History:** `GET messages` returns the last 200 messages, unpaginated. The conversation list is also unpaginated.
- **Not supported:** a video message type (a video picked as a document is sent as a `file`) and reactions.
- **Realtime:** events are broadcast when `BROADCAST_DRIVER=reverb` (`docs/design/realtime.md`); production still runs without it until 1A-02. No push yet (FCM/APNs, 1A-08).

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
- **Gocha AI chat** (`GochaAi/GochaAiChatService`): a stateless general assistant over the history the client sends. It has no tools, no database access and stores nothing.

### Other services
- **Auth:**
  - `OtpAuthService`: email OTP, 6 digits, 10-minute lifetime, 5 attempts, sent via Resend.
  - `FirebasePhoneAuthService`: verifies the ID token through identitytoolkit `accounts:lookup`.
  - `ReviewLoginService`, `AccountLinkService`, `DeviceTokenService` (Sanctum token `device:<uuid>`), `AccountDeletionService`.
- **Safety:**
  - `ContentFilter` masks blocked terms. It runs in the `saving` hooks of `Message` and `Conversation`, including strings inside metadata.
  - Query-builder `update()` skips those hooks.
  - `UserBlock::hiddenUserIdsFor` works in both directions. Respect it in every new chat or search feature.
- **Business:**
  - `BusinessListingService`.
  - `GoogleBusinessImportService` imports from a Maps URL plus the Places API, It no longer fetches or stores Google reviews (Places policy: only `place_id` may be stored). `POST /businesses/mine/{id}/sync-reviews` is a no-op kept for shipped builds, and payloads always return `googleReviews: []`. It no longer fetches Google photos either: import prefills only name, address, website, category, description and Maps URL, and logo/cover come only from the owner's upload. Old clients' `logo_import_path`/`cover_import_path` are ignored. `php artisan gocha:purge-google-import-photos [--dry-run]` (run once after deploy) clears listing logos/covers byte-identical to a `business-imports/` file, then deletes that folder.
- **Other:** `StatusService` (expiry plus hourly `gocha:status-prune`), `ProfileCardService`, `CommunityGroupJoinService`, `GooglePlacesClient`, `VerificationService`.

### Tests
- `tests/Feature` has 30 files (about 201 tests, all passing at the last run); `tests/Unit` has 1. Run with `php artisan test`.
- phpunit uses **SQLite :memory:**, while production is MySQL. Avoid MySQL-only SQL and JSON queries that behave differently.
- Cache, session and mail use array drivers; QUEUE is sync; `OPENAI_API_KEY=test-openai-key`.
- Usual pattern: `RefreshDatabase`, then `User::factory()->create()` (state `aiEnabled()`), then `$this->actingAs($user)->postJson('/api/...')->assertJsonPath(...)`. Other models are created with `::create()` or `forceFill`.

## 3. App (`mobile/gocha-app/`)

### Bootstrap and navigation
- **Entry points:**
  - Native: `index.js` registers `App.tsx` as `GochaApp`.
  - Web: `web/main.tsx` (Vite input `web/index.html`).
  - `App()` awaits `hydrateStoredAccounts()` before rendering.
- **Provider order (do not reorder):** `BootstrapErrorBoundary > SafeAreaProvider > ThemeProvider > AccountsProvider > AuthProvider > LanguageProvider > ChatProvider > AppShell`.
- **AppShell:** fonts, then auth loading, then a splash of at least 1400 ms, then `NavigationContainer`. `SessionBackGuard` stops Back from signing the user out (Android back button and web popstate).
- **Root stack** (`App.tsx`): `Main`, `PublicProfileCard` (deep link `c/:slug`), `StatusViewer`, `StatusComposer`.
- **Auth gate** (`useAuthGate().appPhase` in `src/context/AuthContext.tsx`):
  - `auth` shows `AuthNavigator` (AuthWelcome → Email → Otp).
  - `onboarding` shows `OnboardingScreen`.
  - `consent` (terms and AI consent) shows `ConsentScreen`.
  - `main` shows `RootNavigator`.
- **Tabs** (`src/navigation/RootNavigator.tsx`, custom `MainTabBar.tsx`):
  - ChatsTab (`ChatsStackNavigator`), CatchUpTab, DiscoverTab (`DiscoverStackNavigator`: DiscoverHub, BusinessDetail, BusinessListingForm), SettingsTab (`SettingsStackNavigator`).
  - CallsTab is a placeholder and **web only**.
- **Adding a route:**
  1. Update `src/navigation/types.ts`.
  2. Register it in the navigator.
  3. Add it to the tab-bar-hide lists (`chatsTabBarStyle`, `discoverTabBarStyle`) if it is a full-screen child.
  4. Add it to the `linking` config if it should be deep-linkable.

### State
- **`AccountsContext`:** saved accounts, active account, add/switch/link/unlink. It sets the bearer device token through `applyActiveToken` / `setActiveDeviceToken`. Never set tokens directly.
- **`AuthContext`** (611 lines): user, OTP, review login, phone, onboarding, consent, profile, sign-out, delete, and `appPhase`.
- **`LanguageContext`:** `t(key)`, language, RTL.
- **`ThemeContext`:** `useGochaTheme`, `useThemeStyles`.
- **`ChatContext`** (`src/chat/ChatContext.tsx`, 1624 lines): it re-renders every consumer and holds:
  - chats, messages, drafts, lists and labels, preferences, filters, selection;
  - pin, archive, mute, lock and hide, plus PINs;
  - disappearing-message overrides (30-second tick);
  - group and broadcast creation, `actOnMessage`, Gocha AI chat.
- **Persistence:**
  - `memoryKv.ts` writes through to AsyncStorage on native (`persistentKv.ts`) and uses localStorage on web. `App.tsx` (`hydrateDeviceState`) loads it from disk before the first render.
  - Through memoryKv, both platforms keep: accounts (`accounts/accountStore.ts`), the theme mode (`theme/themeStore.ts`, one per device), and per-account chat state: drafts, lists, labels, disappearing overrides, chat settings with the lock PINs, and a copy of the chat flags (`chat/accountScopedKv.ts`, keys `<base>:<userId>`). Sign-out and account deletion call `clearAccountState(userId)`.
  - Mute, hidden and locked chat flags are **owned by the server** (1A-09): columns on `conversation_participants`, returned on every conversation row (`muted`, `mutedUntil`, `hidden`, `locked`) and set with `PUT /conversations/{c}/preferences`. `chat/chatPreferencesStore.ts` applies a change at once, rolls it back if the save fails, and keeps a per-account device copy (`gocha.chat.flags.v1:<userId>`).
  - The hidden-chats PIN and the chat lock PIN are **device-only** (`gocha.chat.preferences.v1:<userId>`, with the swipe settings). They are never sent to or stored on the server, and sign-out clears them: a chat that is still locked then asks for a new PIN on that device.
  - To persist something new, use memoryKv and add its key to a `hydrateMemoryKv` call that runs before it is read.

### API layer
- **Paths:** `src/config/api.ts` holds `API_BASE_URL` (the web origin, or `https://app.gocha.ai` on native), `API_PATHS` (strings or functions) and `LEGAL_URLS`.
- **Client:** `src/api/client.ts` (1656 lines, about 100 exports). Always go through `apiRequest<T>()`. It:
  - sends `credentials: 'include'`;
  - adds `X-XSRF-TOKEN` from the cookie;
  - adds `Authorization: Bearer <deviceToken>` when a token is set;
  - primes `/sanctum/csrf-cookie` before non-GET requests and retries once on 419;
  - throws `ApiError`, which you display with `src/api/formatApiError.ts`.
- **Auth model:** a Sanctum cookie session on web, a bearer device token on native. There is no refresh token, and tokens never expire.
- **Adding an endpoint:**
  1. Add the path to `API_PATHS`.
  2. Add a typed function in `client.ts`, or in `src/chat/conversationApi.ts` for chat calls.
  3. Call it from a context or screen.
  4. Add a Jest test.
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

### Platform split (web vs native)
- **`.web.ts(x)` twins:**
  - `accounts/persistentKv`, `branding/{characterAvatar,logo}`
  - `chat/{pickMedia,voiceRecording}`
  - `theme/{index,tokens,fonts}`
  - `components/chat/VoiceMessagePlayer`, `components/auth/RecaptchaSlot`, `components/brand/CtaButton`
  - `components/app/{AccountLogoButton,AnimatedHamburgerMenu,DropdownMenu,HeaderOverflowMenu,ProfileAvatar,UniversalLoader}`
  - When you change a shared component, **change its twin too**.
- **Native flags (currently off):**
  - `MEDIA_PICKING_SUPPORTED = false` (`chat/pickMedia.ts`)
  - `VOICE_RECORDING_SUPPORTED = false` (`chat/voiceRecording.ts`)
  - `PHONE_SIGN_IN_SUPPORTED = Platform.OS==='web'` (`auth/phoneSupport.ts`; phone sign-in uses the Firebase web SDK with reCAPTCHA)
  - So native **cannot send images, voice or files, and has no phone sign-in**.
- **Web-only APIs** (`document`, `window.location`, `localStorage`, `navigator.clipboard`) must be guarded with `isWebClient()` or a `typeof` check, or they crash native.
- Native has no camera, photo or microphone permissions (`Info.plist` has no usage strings; `AndroidManifest` has only INTERNET). Add the permission text when you add native media.

### Chat UI
- **Message types:** `src/chat/types.ts` (`text|image|video|voice|sticker|emoji|file|offer|poll|rsvp`).
- **Rendering:** `components/chat/MessageBubble.tsx` switches on the type.
- **Group posts:** `GroupPostCards.tsx` (OfferCard, PollCard, RsvpCard calling `onAct`) and `GroupPostComposer.tsx`.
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
  - `palette.ts`: 24 semantic colour tokens (light and dark), primary `#1B00D8`, dark by default ("Neon Cyber").
  - `tokens.ts`: `spacing`, `radii`, `typography` (4 sizes).
  - Use it as `const { theme } = useGochaTheme()`, then `theme.colors.*`.
  - Most screens hard-code spacing and font sizes, and there are no shared Header, Input, ListRow or Card primitives. A redesign therefore touches most screens.
- **i18n:**
  - Usage: `const { t } = useLanguage(); t('tabs.chats')`.
  - Keys are the `StringKey` union in `src/i18n/strings.ts`. Add a new key to the union and to every language map. 31 languages are listed in `languages.ts`, with RTL support.
  - Many screens still hard-code English.

### Feature status (what is real vs mock)
| Area | Status |
|---|---|
| Email OTP, review login, onboarding, consent, multi-account, delete account | Real |
| Phone sign-in | Web only |
| DM, group and broadcast text chat, receipts, typing, delete, translation | Real (socket when the server publishes one, polling otherwise) |
| Images in chat | Web only |
| Voice notes and files in chat | Real. Uploaded with progress; a failed upload stays in the chat with "Try again" (`ChatContext.deliverUpload`, `retryMessage`) |
| Offer, poll and RSVP group posts | Real |
| Catch Up | Real |
| Gocha AI chat | Real, stateless |
| "Order assistant" chat | Mock (`chat/orderAssistant.ts`, `seedData.ts`) |
| Statuses | Real |
| Profile cards, public `/c/{slug}` | Real |
| Global search | Real (SQL `LIKE` on text) |
| Around Me groups, join requests | Real; shows an empty state (or an error with retry) when the API returns none |
| Discover → Businesses list and detail | **Mock.** It reads `data/mock.ts`; `fetchPublicBusinesses` is never called |
| Business owner listing flow (create, Google import, submit) and admin approve | Real |
| Chatting with a business | **Not built.** `chat_enabled` is in the payload but unused in the app |
| Verification document upload and review | API only; no app UI |
| Settings privacy and notification toggles | Read receipts and notification preferences saved (`/api/me/settings`); read receipts enforced by the server. Notification toggles stay web-only until push (1A-08). "Last seen" is local and web-only: there is no last-seen feature |
| Calls | Placeholder, web only |
| Realtime | Built, off in production until the Reverb runtime exists (1A-02) |
| Push notifications, payments, orders | Not built |

### Admin panel
There is no separate admin website. `screens/settings/AdminReviewScreen.tsx` (Settings → Admin review, shown when `user.isAdmin`) uses the `/api/admin/*` routes for reports, business listings and verifications. Admins are set with `php artisan gocha:admin {email}` (add `--revoke` to remove); it sets `users.is_admin` and exits non-zero for an unknown email.

### Tests and type checking
- **Jest:** 40 files in `__tests__/` (141 tests passing at the last run). Run with `npm test` or `npx jest __tests__/x.test.ts`.
- **jest.config.js:** RN preset, Ionicons and AsyncStorage mocked.
- **Type check:** `npm run typecheck:baseline` fails if `tsc` errors rise above `tsc-baseline.txt` (49 now; the 1A-01 tsconfig fix took it from 199 to 50). CI runs it. Lower the number when you fix errors; never raise it. See the app README.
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
  3. runs `composer install --no-dev`, `migrate --force`, `storage:link`, `gocha:sync-review-login-user`, `config:cache` and `route:cache`;
  4. installs the cron line for `schedule:run`;
  5. runs `scripts/deploy-web-preview-to-contabo.sh`, which builds the web app and rsyncs `web/dist` to `/var/www/html/gocha/public/`.
- **CI:**
  - `.github/workflows/deploy-web-contabo.yml` deploys the **web app only** on pushes to `main` that touch `mobile/gocha-app/**`, then smoke-checks `/` and `/api/health`. CI never deploys the API.
  - `deploy-web-preview.yml` publishes a `gh-pages` preview only.
- **Server:** nginx templates are in `deploy/nginx/`. Root is `public/`; `/api` and `/sanctum` go to `index.php`; everything else falls back to the SPA `index.html` (no-cache). php8.3-fpm, Let's Encrypt, `client_max_body_size 100M`.
- **Runtime:**
  - `QUEUE_CONNECTION=sync`, so there is no queue worker.
  - The scheduler needs the cron line.
  - Avatars, statuses, profile cards and business photos go to the `public` disk and need `storage:link` and a correct `APP_URL`. Chat media, offer images and verification documents go to the `private` disk (1A-16); their signed URLs also use `APP_URL` outside a request.
- **Secrets** live only in Infisical (project `gocha`, env `prod`). Names: `OPENAI_API_KEY`, `GOOGLE_PLACES_API_KEY`, `FIREBASE_WEB_API_KEY`, `FIREBASE_PROJECT_ID`, `FIREBASE_AUTH_DOMAIN`, `FIREBASE_APP_ID`, `GOCHA_REVIEW_LOGIN_EMAIL`, `GOCHA_REVIEW_LOGIN_PASSWORD`, `GOCHA_REVIEW_LOGIN_NAME`, `RESEND_*`, `CONTABO_PRIVATE_SSH_KEY`, `GOCHA_ANDROID_KEYSTORE*`, `GOCHA_PLAY_SERVICE_ACCOUNT_JSON`. Never commit secrets. The gitignored `info.txt` holds keystore credentials: never copy from it.
- **Post-deploy smoke checks** (README "Smoke checks"; required before reporting done):
  - `/api/health` returns 200 with `status: ok`.
  - `/api/version` matches the HEAD SHA.
  - `/` returns 200.
  - `/api/meta` returns 200.
  - The protected endpoints return 401 `UNAUTHENTICATED` when logged out.
  - `/c/{slug}` returns the shell.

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
- **Store metadata and privacy drafts:** `store/` (see `store/README.md`). Keep `ios/GochaApp/PrivacyInfo.xcprivacy` and the store answer sheets (`store/privacy/app-privacy-details.md`, `store/privacy/data-safety-questionnaire.md`) in line with what the app actually collects. Each sheet has a table of answers that change when push, native phone sign-in, calls or AI transcription ship.

## 6. Protected behaviour (do not regress)
- **Google Play and App Store review login:**
  - Typing `google-review@gocha.ai` (or `meta.auth.reviewLoginEmail`) on Sign in or Create account must show a password field and skip OTP, on web and native.
  - Frontend: `src/auth/reviewLogin.ts`. API: `POST /api/auth/review/login`.
  - Tests that must not be weakened: `__tests__/reviewLoginField.test.ts` and `app_gocha/tests/Feature/AuthReviewLoginTest.php`.
- **Session stability** (`.cursor/rules/auth-session-stability.mdc`):
  - Clear the session only on a confirmed 401, 419, `UNAUTHENTICATED` or `CSRF_MISMATCH` from `/api/me`, or on explicit sign-out. Never on 429, 5xx or network errors.
  - Search and conversation calls must never sign the user out.
- **Store-compliance features:** account deletion, block and report, the AI consent screen and terms acceptance (covered by `__tests__/appStoreCompliance.test.tsx`).
- **Web/mobile parity** (`.cursor/rules/web-mobile-parity.mdc`): every feature must behave the same on app.gocha.ai and native. Use `.web.tsx` only for DOM mechanics, and never use `Platform.OS==='web'` to skip a feature, except for the existing documented flags.
- **Removing shipped behaviour:** don't, unless the owner asks.

## 7. Known risks and tech debt
- **Security:**
  - Chat media and verification documents are private since 1A-16, but files uploaded before it stay readable at their old `/storage/...` URLs until the operator runs `gocha:media-make-private --delete-public` (`docs/ops/private-media.md`). Avatars, statuses, profile cards and business photos are still on the public disk by design.
  - Sanctum tokens never expire.
  - Native tokens are stored in plain AsyncStorage.
  - `/auth/switch` and GET `/auth/clear-session` need no login.
- **Policy:**
  - The privacy manifest and store answer sheets match the Phase 1A build (1A-22). They must be updated when push, native phone sign-in or calls ship; the tables in `mobile/gocha-app/store/privacy/` list the changes.
- **Scale:**
  - Message history is the last 200 messages with no pagination; the conversation list is unpaginated.
  - Chat list, message list and send run a fixed number of queries whatever the number of chats, members or messages (checked in 1A-24; `ConversationListPreviewTest` guards the list). The first time an incoming text message is read, its detected language is saved once (`MessageTranslationService::rememberSource`), so the first load of old history writes one row per message.
- **Code:** the giant files (`client.ts`, `ChatContext.tsx`, `ChatDetailScreen.tsx` at 835 lines, `StatusViewerScreen.tsx` at 680, `AuthContext.tsx`) have cross-cutting effects. Make small, targeted edits.
- **Stale docs:** parts of `PRODUCT_ROADMAP.md` and `PLATFORM_MAP.txt` are outdated (they still say "mock" or "no DB"). `docs/AUDIT.md` has the 2026-11 audit.

## 8. Workflow for any change
1. `git pull`, then branch from `main` (`feature/…`, `fix/…`).
2. Make the change on both the backend and the app when needed, keeping web/native parity (check the `.web` twins).
3. Run `php artisan test` (from `app_gocha/`), `npm test` and `npm run build:web` (from `mobile/gocha-app/`). Run `npm run typecheck:baseline` (tsc errors must not rise above the baseline).
4. Commit, push and open a PR to `main`.
5. Deploy only when asked: `scripts/deploy-to-contabo.sh`, then the README smoke checks.
6. Native changes need a version bump and a store build (section 5).

## 9. Rules files
- `.cursor/rules/rulebook.mdc`: follow the external playbook `nateadmin/personal-playbook` (`standards/`), finish deploys with the smoke checks, and end reports with a `Rulebook:` line.
- `.cursor/rules/web-mobile-parity.mdc`, `auth-session-stability.mdc`, `google-review-login.mdc`: summarized in section 6.
