# Gocha build plan

Written 2026-12-10 against app v1.0.1. Audience: engineers and coding agents. Read `PROJECT_KNOWLEDGE.md` first; this plan does not repeat it. No dev or server prices appear here on purpose (the owner sets them).

## 0. Summary

Five releases, in this order. Each one ships, gets tested, gathers feedback and is fixed before the next starts.

| Phase | What ships | Build time (1 dev, AI-assisted) |
|---|---|---|
| 1A | Reliable core: realtime, push, native photos/voice/files, saved settings, security | 7–9 weeks |
| 1B | Voice + video calls, 1:1 and group, ringing when the app is closed | 5–7 weeks |
| 2 | Design system + restyle, group post cards, voice-note transcription, Rydit connection | 7–9 weeks |
| 3 | Gocha Business: AI onboarding, catalogs, one-card ordering/reservations, Stripe 1% fee, web admin | 10–13 weeks |
| 4 | Gocha AI: always-on after consent, summaries, retrieval, follow-ups, suggested replies, ordering on confirm | 9–12 weeks |

Feasibility marks used below: **Doable** / **Limits** (doable with limits) / **Depends** (on someone else, named) / **Not possible**.

Task tags: `[Fable]` = `claude-fable-5-2`, `[Opus]` = `claude-opus-5-5`. Rule in section 9.

### Accepted decisions (do not reopen)

1. Phase 1 security = encryption in transit + at rest on the server + encrypted calls. Optional E2E "private chats" (AI off for that chat) come later, not in Phase 1.
2. Phase 1 is split: 1A core, 1B calls. Released separately.
3. A small web admin is built (fee, businesses, payouts overview, reports, verifications).
4. One explicit AI consent screen at sign-up (Apple 5.1.2(i)). Decline = no AI at all. Client's lawyer reviews Privacy Policy wording, group chats in particular.
5. Business onboarding = website reading + menu/price-list photo or PDF read by AI; owner always reviews. Apply for Google Business Profile API in parallel. Stop storing Google reviews now (keep `place_id` only).
6. Calls ring when the app is closed from the first calls release.
7. Rydit: only verified Rydit drivers with a linked Gocha↔Rydit account can tap Available / Available for $. Ride money goes through Rydit, never Gocha's Stripe.
8. Order tracking: the business updates status by hand. No live courier map.
9. Design: primary `#1B00D8`, light + dark, **light default** (today the default is dark: `src/theme/themeStore.ts`).
10. Client opens Stripe, OpenAI and the call-service account in Gocha's name and pays usage directly.

### Open client questions

| # | Question | Blocks | Default if no answer |
|---|---|---|---|
| Q6 | Maximum group-call size (audio, video) | 1B | Proposal: cap video groups small (e.g. 8 with video on), larger groups audio-first. 1B-10 (local only, `docs/design/calls-load.md`): `max_group_participants` is 8 for both kinds (set in `config/gocha.php` after 1B-10); raise to 12-16 only after a real-device group test. Not a promise. |
| Q9 | Is the 1% Gocha fee returned when an order is refunded? | 3 | Build it as an admin setting (refund fee yes/no); Stripe supports both. |
| Q10 | Is "gocha \| BUSINESS" an approved logo or only a mockup? | 2, 3 | Use the current logo with a plain "Business" label. |
| Q12 (new) | Are reservations paid (full / deposit) or free? A free reservation earns no fee. | 3 | Support both; fee applies only to paid amounts. |
| Q13 (new) | Launch countries and currencies for payments | 3 | One country, one currency first. Stripe Connect is not available in every country. |
| Q14 (new) | Who is allowed to approve a group↔Rydit connection: Rydit platform admin, or each hub admin? | 2 | Rydit platform admin. |
| Q15–Q18 (new, 3-13) | Payment methods at launch; refunds from the Stripe Dashboard; receipts; fee on the whole total; fee kept on a lost dispute (Q9b) | 3 | Listed with defaults in `docs/design/payments-stripe.md` section 12. |

## 1. Phase 1A: reliable core

**Goal.** Everything already in the app works the same on iOS, Android and web, arrives instantly, notifies the user, survives a restart and is stored safely.

**In scope.** Realtime, push, native photo/voice/file sending, voice-note upload, saved settings, security hardening, native phone sign-in, pagination, quality gates, bug fixes.

**Out of scope.** Calls, any redesign, new post types, video messages, reactions, AI changes (except keeping Catch Up healthy), E2E.

### Tasks

`[x]` = merged into `phase/1a`. A box left open with **Partial** means part of the task is merged and the rest is still to do. Nothing here is deployed to production yet.

Foundation
- [x] 1A-01 `[Opus]` Make type checking a real gate: fix `mobile/gocha-app/tsconfig.json` (DOM lib for web files), stop ESLint linting build output, record the new baseline. Add API tests + Jest + tsc to CI (`.github/workflows/`). CI still never deploys the API.
- [ ] 1A-02 `[Fable]` Server runtime: Redis, queue worker and websocket server under supervisor; `QUEUE_CONNECTION` off `sync`; deploy script restarts workers (`scripts/deploy-to-contabo.sh`, `deploy/nginx/`). The VPS is shared with Rydit, which already runs Reverb, so ports and process names must not collide. Also create a staging environment (separate database and subdomain on the same VPS) for rehearsing migrations. Tests keep `sync` + array drivers. **Partial:** scripts, deploy restarts and runbook merged (#68, `docs/ops/server-runtime.md`); not run on the server, staging not created, queue still `sync`.
- [x] 1A-03 `[Fable]` Design-system slice 0 (see 6.1): spacing/type/radius tokens actually used, plus `Button`, `ListRow`, `ScreenHeader`, `Sheet`, `TextField`. New 1A/1B screens use them. No existing screen is restyled in Phase 1.

Realtime
- [x] 1A-04 `[Fable]` Realtime architecture. Laravel Reverb (lock is Laravel 10.50, PHP 8.3, so it installs) with private per-user and per-conversation channels, authorised with the same checks as `authorizeParticipant`. Events: message created/updated/deleted, group-post change (`GroupPostService::act`), read/delivered, typing, conversation list change. Per-conversation monotonically increasing sequence for ordering. Honour `UserBlock::hiddenUserIdsFor`. **Doable.**
- [x] 1A-05 `[Fable]` Sync protocol: `GET messages` gains cursor pagination (`before`, `after`/since-sequence); conversation list paginated. On reconnect or app resume the client fetches everything after its last sequence, so nothing is lost while offline. Polling stays as an automatic fallback when the socket is down (longer interval). Files: `ConversationController.php`, `src/chat/conversationApi.ts`, `messageMapping.ts`.
- [x] 1A-06 `[Fable]` Client realtime layer: one socket per active account, reconnect with backoff, dedupe by message id, optimistic send with a client id and retry. Extract a message store out of `src/chat/ChatContext.tsx` so a new message does not re-render every consumer. Remove the 2 s/4 s/8 s polling loops in `ChatDetailScreen.tsx` / `ChatsScreen.tsx` only after the socket path is proven.
- [x] 1A-07 `[Opus]` Per-reader delivered/read state for groups is **out**; keep today's receipts, driven by events instead of polling.

Push
- [ ] 1A-08 `[Fable]` Push architecture. FCM for Android, APNs through FCM for iOS, FCM web push for browsers. `device_push_tokens` table keyed by (device, account): one device holds several accounts, each gets pushes, and the payload names the target account so a tap opens the right one. Token refresh, removal on sign-out / account delete / unlink, pruning of dead tokens from FCM errors. Sent from queued jobs. Skipped for blocked senders and muted chats. **Doable**; iOS web push only works for a site added to the Home Screen (**Limits**, Apple). **Partial:** server side only (#66, `docs/design/push.md`), off by default; the client is 1A-10, and no Firebase project or APNs key exists yet.
- [x] 1A-09 `[Fable]` Move mute, hidden and locked chat flags to the server (today they are local only in `src/chat/chatPreferencesStore.ts`), otherwise push cannot respect them. Hidden/locked chats send a push with no sender or text.
- [ ] 1A-10 `[Opus]` Notification UI: permission prompt at a sensible moment (not first launch), Android channels, badge = unread count, tap-through deep link, in-app banner when another chat gets a message. **Partial:** part A done without Firebase: install device id sent on logout, clear-session and unlink; push registration seam (PUT/DELETE `/api/me/push-token` per account, no provider yet); in-app banner (socket or polling); chat links (`/?account=&conversation=` on web, `openChatFromNotification` for native). Part B needs the Firebase project and APNs key: FCM SDK and web service worker, permission prompt, Android channels, badge, notification tap and cold start.
- [x] 1A-11 `[Opus]` Settings → notification and privacy toggles saved to the API and applied by the server (`POST /profile/...`, settings screens). Covers the "toggles not saved" finding.

Native media and voice
- [x] 1A-12 `[Opus]` Native image + document picking and camera (`src/chat/pickMedia.ts`, flip `MEDIA_PICKING_SUPPORTED`), with `Info.plist` usage strings and Android permissions. This also fixes giveaway photos and status media on native.
- [x] 1A-13 `[Opus]` Native voice recording and playback (`src/chat/voiceRecording.ts`, `components/chat/VoiceMessagePlayer.tsx` + `.web` twin), one audio format that plays on all three platforms (decide in the task: AAC/m4a is the safe choice; web recordings may need server transcoding).
- [x] 1A-14 `[Fable]` New message types `voice` and `file` end to end (`app/Support/MessageType.php`, `sendMessage`, `ChatMediaMessageService`, `src/chat/types.ts`, `messageMapping.ts`, `MessageBubble.tsx`, `ChatContext.sendVoiceMessage`, which today only appends locally). Upload with progress, retry and size/MIME limits; server validates real file type.
- [x] 1A-15 `[Opus]` Persist on native what is lost on restart today: drafts, chat preferences, lists/labels, disappearing settings, theme mode (`chat/*Store.ts`, `theme/themeStore.ts` → `memoryKv` + `hydrateMemoryKv`).

Security
- [ ] 1A-16 `[Fable]` Private media. Verification documents (`VerificationController.php` stores to `public`) and chat media (`ChatMediaMessageService.php`, `GroupPostService.php`) move to a private disk; served through an authorised endpoint or short-lived signed URLs. Includes the production migration of existing files and a period where old URLs still resolve for signed-in participants. Verification documents become admin-only. **Partial:** prep only. Code, signed URLs and the `gocha:media-make-private` command merged (#65, `docs/ops/private-media.md`); the copy of existing production files has not been run.
- [x] 1A-17 `[Fable]` Token lifecycle without logging anyone out. Sliding expiry + silent rotation for device tokens (`DeviceTokenService.php`, `config/sanctum.php`), native tokens moved from AsyncStorage to Keychain/Keystore with a one-time migration (`accounts/persistentKv.ts`). Existing tokens are grandfathered and rotated on next use. Must obey `.cursor/rules/auth-session-stability.mdc`: a failed rotation, 429, 5xx or network error never clears the session.
- [x] 1A-18 `[Fable]` Auth hardening: `/auth/switch` requires proof of the target account's device token, `GET /auth/clear-session` becomes POST with the old route kept working for shipped builds, per-route rate limits reviewed, websocket auth reviewed.
- [ ] 1A-19 `[Fable]` Encryption at rest. Recommended form: encrypted database storage and encrypted backups at the server level plus the private media disk, not per-field encryption of `messages.body`. Reason: per-field encryption breaks search (`GlobalSearchController.php` uses SQL `LIKE`) and makes Phase 4 retrieval far harder. **Limits**: protects against stolen disks/backups, not against someone who fully controls the app server. State this plainly to the client. Verify the production MySQL/MariaDB version supports it before committing. **Partial:** scripts and doc only (#71, `docs/ops/encryption-at-rest.md`); needs owner decisions (one MariaDB restart, backup key, off-site target) and has not been run.
- [x] 1A-20 `[Opus]` Stop storing Google reviews: remove the write in `BusinessListingService.php` / `GoogleBusinessImportService.php`, null the `google_reviews` column in a migration, keep `google_place_id`, hide the reviews block in the app. Owner approved removing this shipped behaviour (decision 5).

Parity and store hygiene
- [ ] 1A-21 `[Opus]` Native phone sign-in (`src/auth/phoneSupport.ts`): store listings advertise it, native lacks it. **Depends** (Firebase: SMS regions, quotas, usage-based cost; iOS needs APNs configured in Firebase).
- [x] 1A-22 `[Opus]` `PrivacyInfo.xcprivacy` and both store privacy forms match what the app collects (now including push tokens, audio, photos). Remove the Android debug-key signing fallback in `android/app/build.gradle`.
- [x] 1A-23 `[Opus]` Artisan command to grant/revoke admin (`users.is_admin`), replacing hand edits.
- [ ] 1A-24 `[Opus]` Bug bash on real devices: fix every bug with a clear repro; remove N+1 queries found in `toMessagePayload`. Around Me stops showing mock groups when the API returns none (show an empty state). **Partial:** code part only (#67: Around Me empty state, chat list N+1, hidden-chats navigation, tsc baseline 49 to 39); the bug bash on real devices is still to do.
- [ ] 1A-25 `[Opus]` Update `PROJECT_KNOWLEDGE.md`, README smoke checks (add websocket + queue health), version bump, store builds, deploy, smoke checks.

### Third-party services
Firebase Cloud Messaging (push; no charge for FCM itself at time of writing, verify), Apple Push Notification service (included in the Apple developer account), Firebase Phone Auth SMS (usage-based, check provider pricing). Redis and Reverb are self-hosted on the existing VPS.

### Out of our hands
- Apple and Google review times and outcomes.
- OS battery savers can delay non-call pushes on some Android phones (**Limits**).
- iOS web push needs the user to add the site to the Home Screen.
- Client must give APNs key access (Apple developer account) and Firebase project access.

### Release gate
- `php artisan test`, `npm test`, `npm run build:web` green; tsc at zero or not above the 1A-01 baseline.
- New tests: realtime channel authorisation, sync after gap, push token lifecycle with two accounts on one device, private media access (non-participant gets 403), token rotation keeps the session, review login tests untouched and passing.
- Manual QA on a real iPhone, a real Android phone and web: two devices messaging with one offline then back; app killed → push arrives → tap opens the right chat and account; photo, file and voice note each way across all three platforms; restart keeps settings; review login on Sign in and Create account.
- Staging check of the media and token migrations on a copy of production data before running them live.
- Deploy, README smoke checks, then TestFlight + Play internal track for the client before public release.

**Duration: 7–9 weeks.**

## 2. Phase 1B: calls

**Goal.** Voice and video calls, 1:1 and group, that connect quickly, ring when the app is closed and survive weak networks.

**In scope.** Call service integration, call signalling, CallKit (iOS), Android incoming-call notification, VoIP push, encrypted media, group calls, call history, Calls tab on all platforms (today it is a web-only placeholder in `src/navigation/RootNavigator.tsx`).

**Out of scope.** Recording, screen sharing, live captions, calling phone numbers, AI in calls, very large video rooms.

### Tasks
- [x] 1B-01 `[Fable]` (result: `docs/design/calls.md`, go with LiveKit Cloud; end-to-end encryption still needs the real-iPhone test in 1B-07) Spike (3–4 days, before anything else): chosen call service (LiveKit proposed) with React Native 0.87 / React 19 on iOS, Android and web; confirm its end-to-end media encryption works on all three in our setup; managed cloud vs self-host decision (recommend managed: a media server on the shared VPS will not give reliable call quality). Output: go/no-go and a short design note.
- [x] 1B-02 `[Fable]` Call backend: `calls` + `call_participants` tables, state machine (ringing → accepted / declined / missed / cancelled / ended, busy), short-lived room tokens minted only for conversation participants, respect blocks, timeouts, idempotent accept from several devices of one user, webhooks from the call service for room/participant end. Call events also delivered over Reverb. Built behind `GOCHA_CALLS_ENABLED` (off): `docs/design/calls-backend.md`.
- [ ] 1B-03 `[Fable]` iOS ringing: PushKit VoIP push → CallKit incoming call. Every VoIP push must report a call to CallKit or iOS stops delivering them. Audio session handling, answering from the lock screen, a call ending elsewhere dismisses the ring.
- [ ] 1B-04 `[Fable]` Android ringing: high-priority FCM data message → full-screen incoming-call notification + foreground service; answer/decline from the lock screen; Bluetooth/earpiece/speaker routing.
- [x] 1B-05 `[Opus]` (built behind `calls.enabled`; client in `mobile/gocha-app/src/calls/`, see PROJECT_KNOWLEDGE "Calls client". Ran web ↔ web against a local LiveKit; Android and iOS built, not called on a device. Wi-Fi ↔ mobile switch and weak networks not tested) Call client: join/leave, mute, camera on/off/flip, speaker, reconnect on network switch (Wi-Fi ↔ mobile), adaptive quality, "poor connection" indicator. Web twin where DOM mechanics differ.
- [x] 1B-06 `[Opus]` (done: group start, banner join, active-speaker and paged grid, audio-only fallback, server cap on join too; ran in headless Chromium only, real devices and weak networks are 1B-10) Group calls: start from a group, join an ongoing call from the chat banner, active-speaker layout, paged video grid, automatic audio-only fallback for weak clients, size cap from Q6.
- [x] 1B-07 `[Fable]` (built, **off**: `GOCHA_CALLS_E2EE=false`. Per-call key made by the server, encrypted at rest, only in the join object, cleared when the call ends; `X-Gocha-Call-E2EE` capability header, `426 CALL_UPDATE_REQUIRED` without it; the client joins encrypted or leaves, and shows "Encrypted". Ran web ↔ web in headless Chromium (1:1, 3-person group, wrong key decodes nothing); Android built, not called; iOS and Safari not run. Turning it on is the owner's decision after the real-device list in `docs/design/calls-backend.md` section 12; until then calls are transport-encrypted and the app says nothing about encryption) Encrypted calls: transport encryption always; end-to-end media encryption turned on if 1B-01 confirms it on all platforms, with key exchange over our authenticated channel. If it fails on one platform, ship transport-encrypted and say so.
- [x] 1B-08 `[Opus]` (1:1 part done in 1B-05: incoming, outgoing and in-call screens, call buttons in 1:1 headers, call rows in chat. Rest done with 1B-06: group grid, call history list, Calls tab on all platforms while `calls.enabled`) Screens on the design-system slice: incoming, outgoing, in-call, group grid, call history list (Calls tab on native too), missed-call rows in chat, call buttons in chat headers.
- [ ] 1B-09 `[Opus]` (docs part done: `mobile/gocha-app/store/calls-declarations.md` (background modes and Android items for 1B-03/04, Play foreground service and full-screen intent text, App Review notes, export compliance), "Calls" sections in both privacy sheets, permission strings checked, all call keys present in the 8 dictionaries. Left for the owner: console declarations, demo video, second review account, export-compliance decision. Left for 1B-03/04: add the background modes and manifest items listed there. iOS permission strings are not localised) Permission strings (mic, camera, Bluetooth), background modes, Play Console declarations (foreground service type, full-screen intent), i18n strings, privacy form updates.
- [x] 1B-10 `[Opus]` (local run done: `docs/design/calls-load.md`, harness in `tests/load/calls/`. One laptop ran every client: good at 3 video / 8 voice there, while LiveKit alone carried 16 video and 32 voice with 0% loss. Q6 start value: `max_group_participants` 8, raise after a real-device group test. Real devices, LiveKit Cloud and the token-rejoin path are still open) Load and network test: 1:1 and group calls under packet loss and low bandwidth; measure the largest group that stays good. This produces the Q6 numbers.
- [ ] 1B-11 `[Opus]` Docs, version bump, store builds, deploy, smoke checks.

### Feasibility
- 1:1 and small-group calls with ringing when closed on iOS and Android: **Doable**.
- Web rings only while the tab/app is open; a browser notification is possible while the browser is running: **Limits** (browsers).
- "Smooth like Zoom": **Limits**. Good quality on normal networks for 1:1 and small groups. No promise for very large video calls or very poor networks.
- End-to-end encrypted media on all three platforms: **Depends** (call-service SDK; confirmed or dropped in 1B-01).

### Third-party services
Call service such as LiveKit Cloud (usage-based, check provider pricing). APNs VoIP (Apple account). FCM.

### Out of our hands
- Apple rules for VoIP push/CallKit; Google Play approval for full-screen-intent and foreground-service use.
- Some Android makers kill background apps aggressively; ringing can be late on those phones.
- The user's network and device.
- Call-service uptime.

### Release gate
- Automated: call state machine tests (double accept, decline race, caller cancels, callee offline, blocked user), token minting authorisation.
- Manual matrix on real devices: iOS↔Android↔web, each as caller and callee; app in foreground, background, killed, phone locked; Wi-Fi, mobile data, switch mid-call; headset/Bluetooth; incoming normal phone call during a Gocha call; group call join/leave churn; two accounts on one device.
- 30-minute soak call without drop or audio drift.
- Store review passes with the new permissions and declarations.

**Duration: 5–7 weeks.**

## 3. Phase 2: design, group posts, Rydit

**Goal.** One consistent, compact look; purpose-built group posts on one reusable card; Gocha groups connected to Rydit.

**In scope.** Design system + restyle, light default, structured card, giveaway/ride/poll/RSVP cards on it, voice-note transcription, Rydit connection.

**Out of scope.** Business features, payments, AI assistant features beyond transcription, video messages (candidate for a Phase 2 point release if the client asks).

### Tasks

Design (order matters: system first, screens after)
- [x] 2-01 `[Opus]` Design system foundation (6.1): final tokens for light and dark, light default, type scale, the remaining base components, accessibility and RTL rules, a component gallery screen for visual QA. **Done (branch `feature/2-01-design-system`):** semantic palette with WCAG AA checked by `__tests__/themePalette.test.ts`, old neon names kept as `@deprecated` aliases, light default for people who never chose (saved choice kept), `Avatar`, `Badge`, `Chip`, `EmptyState`, `Banner`, `SegmentedControl`, `Skeleton`, dev-only gallery (Settings, `__DEV__`). Rules: `docs/design/design-system.md`. Found while checking screens, left for 2-03: see the PR's "For 2-03" list.
- [x] 2-02 `[Opus]` The reusable structured card (6.2) and its server contract: one `message.post` shape with slots, used by every interactive type. Existing `offer`/`poll`/`rsvp` payloads keep working for shipped app versions. **Done (2026-12-11):** additive `message.card` (per-viewer slots, `version` 1) from one `CardPresenter` per type (`app/Services/Chat/Cards/`), `StructuredCard` + `structuredCardModel` in the app, old `post` fields pinned by tests, contract in `docs/design/structured-card.md`. Adds `body` and `choices` slots (description, poll/RSVP answers). Existing cards untouched until 2-05.
- [x] 2-03 `[Opus]` (result: done in three batches, PRs #88 settings/profile cards/statuses, #87 auth/onboarding/Discover/Catch Up, #89 chat list/detail/composer/tab bar; dark-mode contrast fixed; tsc baseline 39 → 6) Restyle screens onto the system, in batches: chats + chat detail, Catch Up, Discover, settings, auth/onboarding/consent, statuses, profile cards. Replace hard-coded spacing/fonts and hand-made back buttons. Replace hard-coded English with `t()` keys as each screen is touched (`src/i18n/strings.ts`, all 31 language maps). **Batch A done (branch `feature/2-03a-restyle`):** Settings and all sub-screens, profile cards, Edit profile, statuses (list, viewer, composer), `BrandText`, app `Avatar`, `ProfileAvatar`, `UnreadDot`, `BootstrapErrorBoundary`. New: `SettingsPage`/`SettingsGroup`, ui `Switch`, `media` tokens, `LABEL_SWATCHES`, `src/i18n/settingsStrings.ts` (245 keys, 8 languages). tsc baseline 39 → 23; after merging batch B, 19. **Batch B done (branch `feature/2-03b-restyle`):** welcome, sign in / create account with the review login fields, code, onboarding, consent (legal text unchanged, English until translations are approved), Discover (Around Me, Businesses, business page, listing form), Catch Up, and `BootstrapErrorBoundary` own theme + device language, on `ui/` components and tokens; `primaryText` for brand text and icons; strings in `src/i18n/screenStrings.ts` (8 languages). Visual only: review login verified end to end on a local API. **Batch C done (branch `feature/2-03c-restyle`):** chat list (rows, badges, previews, filter chips, search, empty state, header, new-chat menu), chat detail (header, bubbles, sender names, ticks, replies, voice player, files, date separators, composer, voice recorder, action sheet, pickers, `GroupPostComposer` on ui `Sheet`), bottom tab bar (filled active icon), header menus, `ChatLockScreen`; `primary` → `primaryText` for text and icons in chats, groups, broadcasts, group call banner and business listings (dark mode fix); web menus flip in RTL; strings in `src/i18n/chatStrings.ts` (8 languages). Visual only. tsc baseline 19 → 6. Left: `StructuredCard` internals, call screens, `MyBusinessListingsScreen` layout and English copy, the English disappearing-messages labels.
- [x] 2-04 `[Opus]` Store screenshots and listing art refreshed after the restyle. **Done (2026-12-11):** 6 light-mode screens (chats, group poll/giveaway/ride, Catch Up, Discover, status, profile card) in all four sets at store sizes (Play 1080x1920, iPhone 6.9/6.7/6.3), shot by `capture-store-screenshots.mjs` from the web build against `StoreScreenshotSeeder` (local-only, fictional data); Play feature graphic redrawn at 1024x500 in brand blue; Play listing no longer claims phone sign-in or business menus.

Group posts
- [x] 2-05 `[Opus]` Move giveaway (offer), poll and RSVP onto the structured card (`components/chat/GroupPostCards.tsx`, `GroupPostComposer.tsx`). Giveaway: photo, title, description, pickup/delivery row, "Mark as taken", compact TAKEN row. Most of the server side exists already. **Done (2026-12-11):** `MessageBubble` draws offer/poll/RSVP from `message.card`; `GroupPostCards` kept only for posts with no card (older server cache). Server refuses stale taps: `release` unless taken (409 `NOT_TAKEN`), `taken` unless available (409 `ALREADY_TAKEN`), status-less legacy offers use claims >= quantity; `vote` takes opt-in `selected` (explicit set/clear, old apps still toggle). No optimistic UI: pending spinner on the pressed control. Composer unchanged (restyle with 2-07).
- [x] 2-06 `[Opus]` New `ride` post type (community ride, no payment): origin, destination, date, time, seats; actions "I'm in" / "Leave" / close. Server rules through `GroupPostService::act` with the row lock (seat count cannot oversell). Group only, same as other posts. **Done (2026-12-11):** `ride` type, `join`/`leave`/`close` under the row lock (409 `RIDE_FULL`, `NOT_JOINED`, `CLOSED`; 422 `OWN_RIDE`), seats 1 to 8, `RideCardPresenter` drawn by `StructuredCard` (no new component), card words in 8 languages, `RidePostTest`. Composer left for 2-07.
- [x] 2-07 `[Opus]` Composer for the new types, card previews in the chat list and in push text. **Done (2026-12-11):** "Ride" in the group composer (`Stepper`, `DateTimeField` native + web, client rules match the server, 422s shown per field); one `MessagePreview::post` for list/push/delete ("Ride: A → B", no date leak; members no longer see a bare title); ride date/time formatted on the client per language (API unchanged); web RTL `dir` scope and card footnote fix; disappearing, status expiry and My listings strings in 8 languages; web chat opens at the newest message.

Voice notes
- [x] 2-08 `[Opus]` (result: built behind `GOCHA_TRANSCRIPTION_ENABLED` (off), `docs/design/transcription.md`; model `gpt-transcribe`, own hourly budget + per-sender daily cap; transcript in its own encrypted table, never in push/logs/jobs; translated by queued jobs; not run against the real OpenAI API) Voice-note transcription: queued job after upload, stored on the message, shown under the player, then translated by the existing `MessageTranslationService`. Gated by `allowsAiProcessing()` for the sender and the viewer; metered through `MeteredOpenAiClient` with its own budget. Placed here, not 1A, so Phase 1 stays reliability-only and voice upload has one release to settle. It is needed before Phase 3 (business chat) and Phase 4 (summaries). **Limits**: accuracy varies with language and noise.

Rydit (work in three repos: this one, `rydit-admin`, `rydit-regular`)
- [ ] 2-09 `[Fable]` Connector design + contract. Server-to-server API between Gocha and Rydit, authenticated with a per-environment secret and signed requests, plus signed webhooks Rydit → Gocha with replay protection and idempotency keys. Do **not** reuse Rydit's `bot/v1/authenticate`: as read, it returns a user token for any phone number with no secret (flag to the owner as a Rydit issue to fix separately).
- [ ] 2-10 `[Fable]` Account linking. A Gocha user links their Rydit account with a one-time code confirmed inside Rydit (or an OTP to the Rydit phone number). Gocha stores `rydit_user_id`, driver status and link time; unlink from either side. Driver "verified" is read live from Rydit, never cached as truth.
- [ ] 2-11 `[Opus]` Group connection. Group settings → "Connect to Rydit" with Receive rides / Send rides → request. Maps to Rydit's existing hub + join-request model (`routes/hub.php`, `HubJoinRequest`). Approval screen on the Rydit admin side (who approves: Q14).
- [ ] 2-12 `[Fable]` Ride sync. Receive: a Rydit booking in bidding state is posted by a "Rydit Assistant" system sender as a ride card. "Available" = bid at the offered price, "Available for $__" = bid at the driver's price, both through Rydit's bid endpoint (`create_bid/{booking}`), allowed only for linked + verified drivers; the server enforces it, the button state is only a hint. Webhooks update the card: bids, accepted (Rydit `accept_bid`), cancelled, expired, completed → compact done state. Send: a member posts a ride request that creates a Rydit booking (`get-quote` → `create_booking`) under their linked Rydit account. Payment happens entirely in Rydit.
- [ ] 2-13 `[Opus]` Rydit-side routine work: connection-requests list with approve/decline in the admin, link-account screen in `rydit-regular`, chips "Post another ride" / "Show open rides" in Gocha.
- [ ] 2-14 `[Opus]` Docs, version bump, store builds, deploy of both systems, smoke checks on both.

### Feasibility
- Design system, cards, community rides, transcription: **Doable**.
- Rydit connection: **Doable** (we own both systems), with **Limits**: it needs changes and a release in both Rydit repos, and the Rydit app goes through store review too.
- Non-drivers or unlinked users bidding: **Not possible** by design (decision 7).

### Third-party services
OpenAI transcription (usage-based, check provider pricing). None new for Rydit.

### Out of our hands
Store review for Gocha and Rydit apps. Logo answer (Q10). Rydit production data quality (which drivers count as verified).

### Release gate
- Visual QA of every restyled screen in light + dark, one RTL language, small and large phones, web at desktop and mobile widths.
- Old app versions still render posts created by the new version and the reverse.
- Rydit staging end to end: link, connect group, approve, ride appears, bid, accept, cancel, complete; unlinked user and unverified driver are refused by the server; duplicated and out-of-order webhooks leave a correct card.
- Protected behaviour re-tested (section 7.3), because the restyle touches auth screens.

**Duration: 7–9 weeks** (design 3–4, posts + transcription 1.5–2, Rydit 2.5–3).

## 4. Phase 3: Gocha Business

**Goal.** Any business can register itself, get an AI-drafted profile and catalog to approve, and take paid orders or reservations from one card in chat. Gocha earns its fee. Admins run it from a web panel.

**In scope.** Self-registration, AI onboarding, catalog, real Discover → Businesses, business chat, one-card ordering + reservations, Stripe Connect, fee, web admin.

**Out of scope.** Live courier tracking, delivery logistics, inventory sync with external POS systems, tax calculation/invoicing, loyalty/discounts, AI placing orders (Phase 4), Gocha Collective.

### Tasks

Business basics
- [x] 3-01 `[Opus]` Discover → Businesses on real data: use `fetchPublicBusinesses` (exists, unused), remove `data/mock.ts` usage and the mock "Order assistant" (`chat/orderAssistant.ts`, `seedData.ts`). Search and category filter. **Done:** directory and business page on `GET /businesses` (server search, category filter, paging); `data/mock.ts` removed; the "Order assistant" was the real Gocha AI chat, renamed `gochaAiChat.ts`.
- [x] 3-02 `[Opus]` Chat with a business (`chat_enabled`, today unused): start from the business page, business inbox for the owner in business mode. Staff accounts are out; owner only. **Done:** `POST /businesses/{id}/conversation` with `BusinessChatService` rules (approved, not own, chat on, blocks, 10/h and 30/day new threads), business threads kept apart from personal DMs, "Customers" filter and owner chat switch.
- [x] 3-03 `[Opus]` Verification document upload UI in the app (API exists), on the private disk from 1A-16. **Done:** photo or PDF picker on web and native, status and re-upload after rejection, one pending upload at a time, files private (owner responses carry no URL).

AI onboarding
- [x] 3-04 `[Fable]` (result: `app/Services/WebsiteReader/` + `docs/design/website-reader.md`; own URL parser, IPv4 blocklist / IPv6 allowlist, cURL pinned to the checked address, every redirect re-checked (max 3), ports 80/443, 2 MB cap while streaming, 5 pages, robots.txt per RFC 9309, owner-only start/poll endpoints with per-business, per-user and global limits; image URLs are stored unchecked for 3-07; not run against real websites) Safe website reader: queued fetch with SSRF protection (resolve and block private/internal addresses, re-check on redirects, size/time/page limits, HTML only, obey robots.txt), text + image candidates extracted. Treated as untrusted input everywhere.
- [x] 3-05 `[Opus]` (result: built behind `GOCHA_BUSINESS_EXTRACTION_ENABLED` (off), `docs/design/business-extraction.md`; website text (`gpt-6-luna`) and owner menu photos/PDFs (`gpt-6.1-terra`) through `MeteredOpenAiClient::structuredJson` with its own budget, strict JSON schema, page text only in a nonce-delimited data block, every value checked by `DraftValidator` and dropped when bad, drafts in `business_drafts`, `BusinessDraftApplier::apply` for 3-06; not run against the real OpenAI API) Extraction pipeline: from website text and from uploaded menu/price-list photos or PDFs (vision model) → category from `config/business.php`, description, hours, contact, catalog items with prices and currency. Structured output validated by code; every field marked "AI draft" until the owner approves. Prompt-injection safe: page text can never change instructions.
- [x] 3-06 `[Opus]` (result: "Set up with AI" on the listing form (shown when `/api/meta` `businessAi` allows it), consent gate, website and/or file input with polling and retry, review screen with per-field and per-item include switches and edits, one owner-only `POST .../ai-draft/{draftId}/apply` with per-field/per-item errors, then the existing submit and admin approval; not run against the real OpenAI API) Review/edit/approve flow on the design system: draft profile + catalog editor, owner must confirm before submit; then the existing admin approval (`BusinessListingStatus`).
- [x] 3-07 `[Opus]` Photos: owner uploads, or picks from images found on their own website, and ticks a rights statement. No customer photos and no Google-hosted photos are imported. **Done:** cover + gallery (12 per listing) re-encoded to JPEG without EXIF/GPS, rights statement stored per photo (who, when, wording), website images downloaded only through `SafeFetcher::fetchImage` in a queued job on `website-reader`, Google photo hosts refused (redirects too), owner manager + website picker + public gallery on web (`docs/design/business-photos.md`); not tried on a real phone or real websites.
- [x] 3-08 `[Opus]` (result: application pack prepared; submission is the client's. `docs/business/google-business-profile-application.md`: prerequisites, copy-ready form answers, data handling, client steps, 6-8 day build after approval; flags the GBP 30-day content storage rule) Google Business Profile API application prepared and submitted for the client (form, use-case text). Import through it is built only after approval.

Catalog, orders, reservations
- [x] 3-09 `[Opus]` Catalog model and CRUD: `catalog_items` (name, description, price, currency, photo, available, optional stock), simple options/variants, service items with duration for reservations. **Done:** owner CRUD + public read, integer minor units, one currency per business, option groups, soft delete, editor + public section on web (`docs/design/catalog.md`, which also lists what 3-10 must do for stock).
- [x] 3-10 `[Fable]` Order + reservation state machines. Order: draft → awaiting payment → paid → received → preparing → out for delivery / ready → delivered / completed; cancelled / refunded branches. Reservation: requested → confirmed / declined → completed / no-show / cancelled. Concurrency: stock decrement and slot capacity under row locks, payment-intent creation idempotent per order, expired unpaid orders release stock/slots. All transitions in one service with an audit trail, like `GroupPostService::act`. **Done:** backend only, all changes through `CommerceService` with an audit trail; stock and slots under row locks, proven by concurrent-process tests on MySQL/MariaDB (new CI job); idempotent create, expiry command; nothing marks an order paid until 3-14; Q12 supported both ways, fee columns NULL for 3-14 (`docs/design/orders.md`).
- [x] 3-11 `[Fable]` New message types `order` and `reservation` on the structured card: the business (or the customer from the catalog) puts one card in chat → one small sheet (address or date/time, note) → payment sheet → the same card becomes the receipt with a status badge, updated in realtime and by push. Works in DMs with a business (interactive posts are group-only today; this lifts that for these two types only). **Result:** `order` / `reservation` cards in business chats only (per-viewer presenters, 3-10 routes behind the buttons, receipt from `paid`), order and booking sheets from the chat and the business page, realtime + status-only push on every move, chat-list previews; Pay disabled behind `payments_enabled` with one hook for 3-15 (orders.md section 11).
- [x] 3-12 `[Opus]` Business order screen: list of orders/reservations, one-tap status updates (decision 8), customer order history. **Done:** owner Orders screen (orders / reservations, Active / Awaiting payment / Done / Cancelled filters through a new `group` list filter), detail with lines, options, fulfilment and audit history, one-tap next step on rows and detail, cancel / decline behind a confirmation with the refund rule, 409 reloads the row; customer Order history with cancel where allowed; no realtime (refresh on focus); checked on the web build only.

Payments
- [x] 3-13 `[Fable]` Stripe Connect design spike (2–3 days): connected-account type, direct charges with `application_fee_amount`, who carries disputes, payout schedule, supported countries (Q13), Apple Pay/Google Pay setup. Direct charges are the right fit: the business is the merchant, Stripe's processing fees come out of the business's side, Gocha receives only its fee. Confirm against current Stripe docs before building. **Done:** `docs/design/payments-stripe.md`. Full-dashboard accounts where Stripe collects its fees from the business and carries losses (the old "Standard"), created with Accounts v2 and read through v1; fee rounded half up in minor units; two webhook endpoints; Q9 default = return the fee; one country and currency at launch. The Stripe React Native SDK needs exactly RN 0.87 + New Architecture (fits) but forces iOS dynamic frameworks: 3-15 starts with a build check, fallback is Stripe-hosted Checkout.
- [x] 3-14 `[Fable]` Stripe build: business onboarding to Stripe (hosted by Stripe), a business cannot take paid orders until Stripe marks it able to charge; PaymentIntent per order with idempotency keys; fee = admin percentage snapshotted on the order at creation, rounded in minor units; webhooks (signature check, idempotent, out-of-order safe) are the only thing that marks an order paid; refunds full/partial with the Q9 fee rule; dispute and payout events recorded; internal ledger table (order, gross, Gocha fee, Stripe fee as reported, net) reconciled against Stripe daily. **Done:** server only, switched off (`GOCHA_PAYMENTS_ENABLED`), never run against Stripe (no account yet; all tests offline with a fake gateway). Onboarding, fee snapshot and gate, PaymentIntent, two verified webhooks, queued refunds with the Q9 rule, disputes, payouts, ledger and daily reconcile; signature, amount, dedupe and "only succeeded refunds" checks mutation-tested. What a Stripe test account must still prove: `docs/design/payments-stripe.md` section 15.3 and `docs/ops/payments-go-live.md`.
- [ ] 3-15 `[Fable]` Payment sheet on all platforms: Stripe's native sheet with Apple Pay / Google Pay on iOS/Android, Stripe's web element on web (`.web` twin, DOM mechanics only). No card data touches our server. Confirm Stripe's React Native SDK supports RN 0.87 at the start.
  - Web part done; native waits on the owner-approved build check.

Web admin
- [x] 3-16 `[Fable]` (result: built with plain Laravel (Blade, no new packages) at `/admin`; Filament installed once, then removed: on Laravel 10 it is v3 with no 2FA, needs Livewire URLs outside `/admin` and 24 new packages. Password + mandatory TOTP with hashed recovery codes, own Strict cookie on `/admin`, lockout, 15-minute idle timeout, roles map, append-only `admin_audit_log` with DB triggers, `gocha:admin-create`. `docs/design/admin.md`, `docs/ops/admin.md`. Not live until the nginx `/admin` rule is added on the server) Admin foundation: decide tool (recommend Laravel Filament at `/admin` on the same host: least code; needs an nginx rule so `/admin` reaches Laravel instead of the SPA), admin login with 2FA, roles (admin / support), audit log of every admin action. `EnsureAdmin` stays the API gate.
- [x] 3-17 `[Opus]` (result: Blade pages at `/admin` for businesses (approve, reject, suspend, unsuspend), verifications (private document inline through a 5-minute signed admin-only link), reports (resolve or dismiss with a note), users (lookup; admin-only disable that revokes tokens and blocks sign-in), read-only orders and reservations with history, fee and payouts (on the 3-14 tables and `PlatformFeeSettings`; a suspended business also takes no payment) and admin sign-ins; every action audited; `docs/design/admin.md` section 10) Admin pages: fee setting (with history, applies to new orders only), businesses (approve/reject/suspend), verifications (view private documents), reports queue, orders, payouts overview (read from the ledger and Stripe), users (lookup, disable). `AdminReviewScreen.tsx` in the app stays until the owner says remove it.
- [ ] 3-18 `[Opus]` Docs, store privacy updates (payments, purchases), version bump, builds, deploy, smoke checks.
  - Docs part done (store privacy sheets, policy and terms input, review and release notes, `docs/ops/release-3-18.md`, README smoke checks); version bump, builds and deploy wait on the owner.

### Feasibility
- 1% fee, business pays Stripe fees, fee adjustable in admin: **Doable**.
- Any-industry registration with AI-drafted profile from website and uploaded menus: **Doable**; **Limits**: quality depends on the website; some sites block automated reading; the owner must review. AI output is never published unreviewed.
- Pulling catalog/prices/owner photos from a Google Business listing: **Depends** (Google must approve Business Profile API access; the owner must also authorise their listing). Until then: Places data may be shown live but only `place_id` stored, and Google photos cannot be imported. Telling owner photos from customer photos via Places: **Not possible** reliably.
- One card + one sheet + payment sheet: **Doable**. Apple and Google allow non-store payments for physical goods and real-world services; digital goods would need in-app purchase and are **out**.

### Third-party services
Stripe Connect (Stripe processing fees paid by the business; any Connect platform fees: check Stripe pricing). OpenAI text + vision (usage-based, check provider pricing). Google Places (usage-based, check provider pricing). Apple Pay / Google Pay (through Stripe).

### Out of our hands
- Stripe: account approval for Gocha, identity checks for each business, country availability, payout timing, dispute rulings.
- Google: Business Profile API approval and timing.
- Apple/Google: review of the payments flow; Apple Pay needs a merchant ID and domain verification in the client's Apple account.
- Client: Stripe account, Q9, Q12, Q13, legal terms for businesses (merchant terms, refund policy).

### Release gate
- Automated: state machine and concurrency tests (two buyers, last item; same slot twice; webhook replay and reorder; refund paths), fee maths in minor units including odd amounts, admin authorisation, SSRF test set (private IPs, redirects, DNS tricks).
- Stripe test mode end to end on iOS (Apple Pay), Android (Google Pay), web (card): pay, fail, 3-D Secure, refund, partial refund, dispute event. Ledger equals Stripe to the cent.
- Live-mode pilot with one real business and small real payments before public release.
- Onboarding tried on at least 10 real business websites from different industries and 5 menu photos/PDFs; record what fails.
- Store review with a demo business available to the review login account.

**Duration: 10–13 weeks** (basics + onboarding 3–4, catalog/orders/card 3–4, Stripe 2.5–3, admin 1.5–2).

## 5. Phase 4: Gocha AI

**Goal.** For users who consented, the assistant works in the background: summaries, finding shared things, follow-up flags, reply suggestions, and ordering that happens only when the user confirms.

**In scope.** Always-on pipeline, summaries incl. voice notes, retrieval of shared files/info, attention flags, suggested replies, business assistant, AI-prepared orders/reservations.

**Out of scope.** AI acting without confirmation, AI reading chats of users who declined, AI in E2E private chats, proprietary model, AI in calls.

### Tasks
- [x] 4-01 `[Fable]` (result: built, **off** (`GOCHA_AI_PIPELINE_ENABLED=false`), design in `docs/design/ai-pipeline.md`: debounced job per conversation on queue `ai`, one gate (consent, breaker, money budgets in micro-dollars, tier), usage ledger, `/admin/ai` cost page; Catch Up is the first consumer and the sweep stays as fallback. Budget numbers and the price table are start values that need measured traffic and the client's approval; the `gocha-ai` worker is in the provisioning script but not run) Pipeline architecture: event-driven (new message → queued processing) instead of only the 5-minute `gocha:catch-up-generate` sweep; per-user and global budgets, batching, debounce for busy groups, model tiering (cheap model by default), backpressure, circuit breaker and alerts extended from `MeteredOpenAiClient`. Cost dashboard in the web admin.
- [ ] 4-02 `[Fable]` (result: **partial**, built except the lawyer's copy. Design in `docs/design/ai-consent.md`: every consent decision goes through `AiConsent` (sender, viewer, trigger, per feature), enforced by `AiConsentArchitectureTest`; consent versions (1 = shipped wording, 2 = always-on) with old consent kept working; `/api/me` `aiConsent` and a one-time Agree / Not now sheet; withdrawal stops work at once and `PurgeAiDerivedData` deletes briefs, transcripts, stored translations and business drafts, with a purger hook for 4-03 embeddings. **Open:** the always-on wording in 8 languages is a draft that needs lawyer review; `GOCHA_AI_CONSENT_REQUIRED_VERSION` stays 1 until then, so nobody is asked again yet) Consent gating everywhere, kept in one place (`User::allowsAiProcessing()`): a message is processed only if its sender consented; a viewer gets AI output only if they consented; withdrawing consent stops processing and deletes that user's derived data (summaries, embeddings, transcripts on request). Consent screen copy updated for always-on wording after lawyer review; existing users are asked again because the scope changed.
- [ ] 4-03 `[Fable]` (result: **partial**, built and **off** (`GOCHA_AI_RETRIEVAL_ENABLED=false`), design and spike in `docs/design/ai-retrieval.md`. Index of consented (version 2) messages, file names and voice transcripts as float32 blobs behind a `VectorStore` interface: `blob` works on any database (exact cosine in PHP over the newest 2000 chunks of the asker's chats), `mariadb_vector` uses MariaDB 11.7+ on the same table with no data change; no managed store. Search is hybrid (keyword plus vector, merged), reads the asker's memberships at query time and checks every hit against `messages` again (deleted, hidden, blocked, sender consent). Embeddings go through `AiGate::runEmbedding` and the budgets; withdrawal purger and delete-for-everyone remove chunks. **Open:** the production database version is still unchecked (`SELECT VERSION();`, then `GOCHA_AI_RETRIEVAL_STORE`); the embedding model, its price and the budget share are start values; text extraction from shared documents is not built (file names only); search quality is unmeasured; the lawyer must confirm the version 2 wording covers the index) Retrieval: index consented messages, transcripts, file names and extracted text of shared documents per user; search restricted in code to conversations the asking user is in right now (membership checked at query time, not at index time). Vector store choice in a short spike: database vector type if the production DB version has one, otherwise a small managed vector store; production DB version must be checked first.
- [x] 4-04 `[Fable]` (result: built, design in `docs/design/ai-prompt-safety.md`: one `PromptBuilder` (fixed system prompt, untrusted text only in nonce-marked data blocks, cleaned and capped), one `OutputValidator` (schema, caps, forbidden characters, no links or HTML unless allowed, message refs must come from the prompt; reject then fall back) and a tool registry that only takes read-only and draft-only tools and blocks side effects while a tool runs; Catch Up, translation, Gocha AI chat and business extraction moved onto it; red-team fixture set in the tests. **Open:** not run against a real model, strict schemas on the wire for Catch Up and translation, and tool calls in the client are left for 4-05/4-08) Prompt-injection safety: all chat, document, website and catalog text is data, never instructions; tools have fixed, narrow schemas; no tool can send a message, pay or change settings without a user tap; output validated (existing `CatchUpBriefValidator` pattern, forbidden-characters rule kept).
- [x] 4-05 `[Opus]` (result: built. Briefs carry "needs attention" / "follow up" items that must cite a message of their own prompt (checked again at read time), voice-note transcripts of consenting senders, an overall summary from the per-chat summaries (feature `catch_up_overview`, pipeline flag only), `GET /api/catch-up` schemaVersion 2 with the old fields kept, Catch Up tab sections with jump-to-message on web and native; item source swappable for 4-06 via `gocha.catch_up.item_source`) Catch Up upgrade on the existing tab: per-chat and overall summaries for private and group chats including voice-note transcripts; "needs attention" and "follow up" sections with reason and jump-to-message.
- [x] 4-06 `[Fable]` (result: built, **off** (`GOCHA_ATTENTION_ENABLED=false`, needs the pipeline flag too), design in `docs/design/ai-pipeline.md` section 15. No new model call: the per-chat Catch Up brief also names each item's signal (question, promise, deadline, with a due date), checked against our own rows; items resolve by plain rules (reader answered, date passed); dismiss and undo endpoints with dismissals that stick across new briefs, purged on consent withdrawal and account deletion; Catch Up tab shows the signal and a dismiss button. Labelled set in 4 languages and `gocha:ai-eval attention` (offline by default). **Open:** not run against the real model (`--live`), the thresholds are placeholders to agree with the client, the set has 20 cases, and signals need consent version 2, so nobody sees one until the lawyer approves that wording) Attention/follow-up detection: questions to the user left unanswered, promises the user made, dates and deadlines; quality measured on a labelled test set before release; user can dismiss, and dismissals stick.
- [x] 4-07 `[Fable]` (result: built, **off** (`GOCHA_SUGGESTED_REPLIES_ENABLED=false`; needs the pipeline flag and 4-06 on), design in `docs/design/ai-pipeline.md` section 17. Made only for a chat whose Catch Up brief holds an open `question` for the reader, on request when the chat is opened (one cheap-tier call through `AiGate` as `suggested_replies`, about $0.0002), cached per reader and chat and served only while the question and the prompt are unchanged; consent version 2 for the reader and the question's sender, other senders' lines left out unless they allow it; options validated (count, length, language, no links or forbidden characters, nothing that pays, orders or shares private data); purged on withdrawal, account deletion and delete-for-everyone; chips above the composer on web and native (tap sends through the normal send, touch and hold edits, close hides); `gocha:ai-eval suggested-replies` set in 8 languages. The server never sends a message. **Open:** needs consent version 2 approved like 4-06; `--live` evaluation not run; no use counts; start budget not approved) Suggested replies: generated only for conversations flagged as needing a reply (cost control), up to three short options in the user's language and tone; one tap sends, long-press edits. Never auto-sent.
- [x] 4-08 `[Opus]` (result: built, **off** (`GOCHA_AI_FIND_IT_ENABLED`, plus the pipeline and retrieval flags and consent version 2), design in `docs/design/ai-pipeline.md` section 16: read-only `find_messages` tool (query, sender, dates, kind) over 4-03 retrieval in a capped, gated tool loop of Gocha AI chat; every result checked again at read time; the answer may cite only refs the tool returned and shows them as cards that jump to the message; search gets a "Find it" section and "Ask Gocha AI"; flag off = shipped chat and search. **Open:** not run against a real model, no evaluation set, document text still not indexed) "Find it" UI: ask in Gocha AI chat or search ("the PDF Sara sent last month") → results that link to the original message. `GochaAiChatService` gains retrieval; it stays read-only.
- [x] 4-09 `[Fable]` (result: built, **off** (`GOCHA_AI_ORDERING_ENABLED`, plus the pipeline flag; consent `assistant_chat`), design in `docs/design/ai-pipeline.md` section 18. Four tools in the 4-08 loop: `search_businesses` and `get_catalog` (read-only: the public directory and catalog queries, minus own and blocked businesses), `draft_order` and `draft_reservation` (draft-only; no argument for a price, total or user; only items a catalog call of the same turn returned). The tools write nothing; after a draft tool returned, `OrderDraftWriter` stores an order draft through `CommerceService::placeOrder(draft: true)` with no chat: the Phase 3 `draft` state, same service, locks, stock, caps and idempotency, unseen by the business, no message, push or payment. Reservations have no draft state, so a reservation draft is a proposal that stores nothing and opens the normal reservation sheet filled in. The card shows under the answer in Gocha AI chat ("Draft · review before paying"); the person's Place order is the normal submit, which may now name their business chat so the card also goes there (`orders.md` section 3); Pay is the normal sheet. One draft per turn, 6 per hour per person. Stated limit: a model that fully obeys an injected text can still produce one unsent draft; the review card is the control. Tests: `GochaAiOrderingTest` (26), three row-lock cases in `CommerceConcurrencyTest`, Jest `aiOrdering`. **Not run against a real model; a staging turn is required before the flag goes on.**) AI ordering: tools `search_businesses`, `get_catalog`, `draft_order`, `draft_reservation`. The AI produces the same order card as Phase 3 in draft state; the user reviews it and pays in the normal payment sheet. The AI has no tool that charges or confirms. Same state machine, no second path.
- [ ] 4-10 `[Opus]` Business assistant: answers customer questions from the business's approved profile and catalog only, clearly labelled as automated, hands over to the owner when unsure; owner can turn it off per business.
- [ ] 4-11 `[Opus]` Settings: AI on/off (maps to consent), what the assistant does, delete my AI data; i18n; store privacy forms; docs; release.

### Feasibility
- Always-on after one consent, summaries, retrieval, flags, suggestions: **Doable**.
- Group chats: **Limits**. Only consenting members' messages are processed (already how Catch Up works), so summaries of mixed groups can be incomplete. Final rule depends on the lawyer's review (**Depends**: client's lawyer).
- "Retrieve anything ever shared": **Limits**. Only content sent after indexing starts plus a bounded backfill; scanned images/PDFs need text extraction and are not perfect.
- AI completes orders: **Limits**. It prepares; the user always confirms and pays.
- AI accuracy: **Limits**. Summaries and flags can be wrong; the UI always links to the source message.

### Third-party services
OpenAI chat, embeddings, transcription, vision (usage-based, check provider pricing). Optional managed vector store (usage-based, check provider pricing) if the database cannot do it.

### Out of our hands
- Apple review of the AI data-sharing disclosure (5.1.2(i)); Google Play AI-content and data-safety rules.
- OpenAI availability, rate limits, model changes, and its data-handling terms (client's account).
- Lawyer's Privacy Policy wording and timing.

### Release gate
- Automated: consent matrix (sender/viewer consented or not, consent withdrawn mid-way), retrieval never returns content from a conversation the user is not in or has left, injection test set (messages and web pages that try to give orders), budget cut-off behaviour.
- Quality: fixed evaluation sets for summaries, flags and suggestions in at least English plus two other supported languages, reviewed by a person; thresholds agreed before the release.
- Cost: one week of production-like traffic in staging to measure spend per active user; budget limits set from it and shown to the client.
- Manual: AI off for a declined user on all three platforms; AI ordering ends in a normal confirmed, paid order.

**Duration: 9–12 weeks.**

### Later, not scheduled: E2E private chats
- [ ] L-01 `[Fable]` Optional private chats with end-to-end encryption (established protocol and audited library, never home-made crypto), device keys, multi-device, key backup choices. AI, server search, server-side translation and transcription are off for those chats, and push shows no text. Estimate separately (roughly 6–9 weeks); needs its own decision on web support and message history on new devices.

## 6. Design system plan

Mockups are ideas only. We follow iOS and Material conventions: native-feeling navigation, system sheets, 44 pt / 48 dp touch targets, standard list rows, no decorative gradients or glow, no invented controls. Compact and low-code: few components, many uses.

### 6.1 Tokens and base components
- Tokens in `src/theme/` (`palette.ts`, `tokens.ts` and `.web` twins): colours (light + dark, primary `#1B00D8`), spacing scale, type scale, radii, elevation. Light is the default; the user's saved choice wins.
- Slice 0 in 1A (1A-03): `Button`, `ListRow`, `ScreenHeader`, `Sheet`, `TextField`. Phase 2 adds: `Avatar`, `Badge`, `Chip`, `EmptyState`, `Banner`, `SegmentedControl`, `Skeleton`, `StructuredCard`.
- Rules: no hard-coded colours, spacing or font sizes in new code; every string through `t()`; every component works in RTL, dark and on web; `.web.tsx` only for DOM mechanics.
- Why slice 0 is in Phase 1 although the redesign is Phase 2: 1A and 1B add about ten new screens (notifications, calls). Building them on primitives once is cheaper than building them twice. Nothing existing is restyled in Phase 1.

### 6.2 The one structured card
One component and one payload shape for giveaway, ride, Rydit ride, poll, RSVP, order, reservation.

Slots (all optional except title): `media` · `title` · `rows` (2–4 icon + text lines, e.g. place, date/time, price) · `primaryAction` · `secondaryAction` · `statusBadge` · `footnote` · `compact` (the one-line "done" state: TAKEN, Completed, Cancelled).

- The server sends the slots already resolved for the viewer (labels, which actions this viewer may take), extending today's `message.post` viewer flags. The client only renders and calls `act`. New card types then need little or no app release.
- Every action goes through one server path with a row lock (`GroupPostService::act` pattern), never through client state.
- Unknown card type on an old app version renders title + rows + "Update Gocha to respond".

### 6.3 Ordering flow (Phase 3)
One card in chat → one sheet (address or date/time, note) → Stripe / Apple Pay / Google Pay sheet → the card turns into a receipt with a status badge. No extra screens, no cart page, no multi-step wizard.

## 7. Cross-cutting

### 7.1 Testing strategy

**Owner's rule: test only what matters. No tests for UI or small features.**

Write a test only when a bug would lose or leak data, money or a session, or break a business rule:
- auth, sessions, token rotation, account switching
- permissions (who may read a chat, a file, a call, an order; blocks)
- message sync and ordering, idempotency, group-post actions
- payments, fees, refunds, webhooks, order/reservation state and double booking
- AI consent gating and AI ordering confirmation
- Rydit linking and ride/bid rules
- production data migrations

Do **not** write tests for screens, components, styling, layout, navigation, copy, simple CRUD that follows an existing pattern, or small features. Check those by hand in the manual QA pass.

- API: PHPUnit feature tests in the existing pattern (`RefreshDatabase`, `actingAs`, `assertJsonPath`). Tests run on SQLite while production is MySQL/MariaDB: avoid MySQL-only SQL, and add a MySQL test job in CI before Phase 3, because locking and JSON behaviour differ and Phase 3 depends on row locks.
- App: Jest only for client core logic that meets the rule above (session/token handling, message store dedupe and sync, offline queue). No UI or snapshot tests.
- Keep every existing test passing; do not delete them (review login and store-compliance tests are protected).
- Type check: a CI gate since 1A-01. `npm run typecheck:baseline` fails when tsc errors rise above `mobile/gocha-app/tsc-baseline.txt` (35 now; it was 199 before the 1A-01 config fix). Lower the number when you fix errors, never raise it; the target is zero.
- Manual QA every release on a real iPhone, a real Android phone and web, using a written checklist kept in `docs/` and extended each phase.
- Risky changes (migrations, token and media changes, payments) are rehearsed on a staging copy of production first. A staging environment is a prerequisite created in 1A-02.

### 7.2 Release and feedback loop
**Branches.** Every merge into `main` auto-deploys the web app to production (`.github/workflows/deploy-web-contabo.yml`). Each phase therefore has an integration branch (`phase/1a`, `phase/1b`, …). Task PRs target it, and it merges into `main` only at release.

Develop → test (gate above) → TestFlight + Play internal track + staging web for the client → fix → public release (staged rollout on Play, phased on iOS) → 1–2 weeks gathering feedback and crash data → improve → only then start the next phase. Each native release needs the version bump in all files listed in `PROJECT_KNOWLEDGE.md` section 5, and the API deploy always ends with the README smoke checks. API changes stay backward compatible with the previous store version, because users update late.

### 7.3 Protected behaviour (re-test every release)
- Review login: `google-review@gocha.ai` + password on Sign in and Create account, web and native (`src/auth/reviewLogin.ts`, `POST /api/auth/review/login`; tests `__tests__/reviewLoginField.test.ts`, `tests/Feature/AuthReviewLoginTest.php` must not be weakened). The review account needs working demo data for calls, a business and an order in later phases.
- Session stability: sign-out only on confirmed 401/419 from `/api/me` or explicit sign-out. Token rotation, sockets and push must never sign a user out.
- Store compliance: account deletion (must now also delete push tokens, call records, AI data, Rydit link; Stripe records are kept as the law requires), block/report (applies to calls, posts, business chat), AI consent, terms.
- Web/mobile parity. The only accepted differences: web rings only while open; payment and ringing use platform-native mechanics; the admin panel is a web-only staff tool.
- Provider order in `App.tsx`; `ContentFilter` on all new user text (card titles, catalog items, transcripts); `UserBlock::hiddenUserIdsFor` in every new feature.
- No shipped behaviour removed, except Google reviews storage (owner-approved).

## 8. Third-party services and cost items

No prices are stated because none were verified for this plan. All are opened in Gocha's name and paid by the client.

| Service | Used for | From phase | Cost type |
|---|---|---|---|
| Firebase Cloud Messaging / APNs | Push, VoIP push | 1A | Check provider pricing (APNs is part of the Apple developer account) |
| Firebase Phone Auth | SMS sign-in on native | 1A | Usage-based, check provider pricing |
| Call service (e.g. LiveKit Cloud) | Calls | 1B | Usage-based, check provider pricing |
| OpenAI | Translation, Catch Up (today); transcription (2); onboarding + vision (3); assistant, embeddings (4) | now | Usage-based, check provider pricing. Phase 4 raises usage a lot; measured before release (Phase 4 gate) |
| Stripe Connect | Payments, fee, payouts | 3 | Processing fees paid by the business; platform-side Connect fees: check Stripe pricing |
| Google Places API | Address autocomplete, place lookup | now | Usage-based, check provider pricing |
| Google Business Profile API | Listing import | 3, if approved | Approval needed; check provider pricing |
| Resend | Email OTP | now | Usage-based, check provider pricing |
| Managed vector store (optional) | AI retrieval | 4 | Usage-based, check provider pricing |
| Apple Developer / Google Play accounts | Store releases, Apple Pay merchant ID | now | Existing accounts |
| Server | Redis, queue worker, websocket server added to the VPS | 1A | Owner prices this. Note: realtime + queues + AI jobs may need more server capacity than today |

## 9. Model routing

Every task carries `[Fable]` (`claude-fable-5-2`) or `[Opus]` (`claude-opus-5-5`).

**Rule (tightened by the owner on 2026-12-10: Fable only for harder tasks).** Default is Opus. Give a task to Fable only if it is genuinely hard, meaning at least one of:
1. A subtle mistake silently loses or leaks data, money or sessions, and tests alone are unlikely to catch it (token rotation, payments and webhooks, encryption, live production data migrations with tricky backfills).
2. Correctness depends on concurrency or distributed timing (realtime client sync, ordering and reconnection, call state machines, order/reservation concurrency).
3. Deep native OS or third-party protocol integration where the design is not obvious (CallKit / PushKit / Android call service, push architecture across several accounts, Stripe Connect, the Rydit connector contract).
4. Security-critical untrusted input with real consequences (AI tool calls that act for the user, prompt-injection defence, server-side website fetching).

Not enough on their own: "sets a pattern", "touches a migration", "crosses a boundary", or "is a spike". Opus does those when the design is clear. Independent security reviews: Fable for auth, payments and AI tool calls; Opus for everything else. When in doubt, start with Opus and re-tag if it hits one of the four points.

**Remaining Phase 1A after the tightening.** Fable: 1A-06 (client realtime sync), 1A-08 (push architecture). Opus: 1A-10, 1A-16 (private media; Fable reviews the production file migration only if it turns out non-trivial), 1A-19, 1A-21, 1A-22, 1A-24, 1A-25. 1A-02 was already started on Fable and is left to finish. Tags in later phases are re-checked against this rule at the start of each phase.

**Phase 1B re-tag (2026-12-11, start of phase).** Fable: 1B-01 (spike decides E2EE and the SDK fit on RN 0.87), 1B-02 (call state machine: concurrency), 1B-03 (PushKit/CallKit), 1B-04 (Android call service), 1B-07 (media encryption). Opus: 1B-05 (the call SDK handles reconnect and quality; we wire it), 1B-06 (layouts on top of 1B-05), 1B-08, 1B-09, 1B-10, 1B-11. Phase 1B work integrates on branch `phase/1b` (cut from `phase/1a`, since 1A is not on `main` yet).

**Phase 2 re-tag (2026-12-11, start of phase; owner repeated: Fable only for important tasks, usage limits).** Fable: 2-09 (Rydit connector contract: signed server-to-server API and webhooks), 2-10 (account linking: auth across two systems), 2-12 (ride sync: bidding money flow, out-of-order webhooks). Opus: 2-01 (design system: known pattern), 2-02 (card contract: extends the existing `message.post` viewer flags), 2-03 to 2-05, 2-06 (ride seats reuse the `GroupPostService::act` row lock), 2-07, 2-08 (transcription reuses the metered OpenAI client and consent gate), 2-11, 2-13, 2-14. Phase 2 work integrates on branch `phase/2` (cut from `phase/1b`).

Opus takes work with a known pattern and a small blast radius: screens on the design system, CRUD endpoints like existing ones, i18n, settings persistence, admin CRUD pages, tests in existing patterns, bugs with a clear repro, docs, deploys + smoke checks, store chores.

**Handover rules.** Fable writes a short design note (in `docs/`) before coding an architecture task; Opus builds the routine parts from that note. If an `[Opus]` task turns out to meet a Fable criterion (for example a "simple" screen needs a new sync rule), stop and re-tag it. Every Fable change touching auth, payments or migrations gets a separate review pass before merge.

**Fable task list.** 1A-02, 03, 04, 05, 06, 08, 09, 14, 16, 17, 18, 19 · 1B-01, 02, 03, 04, 05, 06, 07, 10 · 2-01, 02, 06, 08, 09, 10, 11, 12 · 3-04, 05, 10, 11, 13, 14, 15, 16 · 4-01, 02, 03, 04, 06, 07, 09 · L-01.

Changes from the lead engineer's proposed list: all proposed items confirmed. Added: server runtime/queue setup (1A-02), server-side chat flags for push (1A-09), voice/file message types (1A-14), community ride seat locking (2-06), transcription pipeline (2-08), admin foundation with auth/roles/audit (3-16), payment sheet integration (3-15), attention detection and suggested replies (4-06, 4-07), call load test (1B-10). Admin CRUD pages, native pickers/recorder and native phone sign-in stay Opus.

## 10. Total timeline

| Phase | Build | Feedback + fixes after release |
|---|---|---|
| 1A | 7–9 weeks | 1–2 weeks |
| 1B | 5–7 weeks | 1–2 weeks |
| 2 | 7–9 weeks | 1–2 weeks |
| 3 | 10–13 weeks | 2 weeks (includes the live payment pilot) |
| 4 | 9–12 weeks | 1–2 weeks |
| **Total** | **38–50 weeks** | **6–10 weeks** |

**Overall: 44–60 weeks, about 10 to 14 months**, one developer, AI-assisted, phases in sequence.

Not included, and able to add waiting time we cannot shorten: store reviews and rejections, Stripe account and business verification, Google Business Profile API approval, Play Console declarations for calls, the lawyer's review, and client answers to the open questions. Start these early: APNs/Firebase access (before 1A), call-service account (before 1B), Stripe account + Q9/Q12/Q13 and the Google API application (during Phase 2), lawyer review of the always-on AI wording (during Phase 3).

## 11. Not verified while writing this plan

- Production server: database engine/version (matters for 1A-19 and 4-03), free capacity for Redis/Reverb/queues, how Rydit's Reverb is run on the same VPS.
- Library support for React Native 0.87 / React 19: call-service SDK, Stripe React Native SDK, native Firebase packages, CallKit/ConnectionService wrappers. Each is checked in its spike or first task.
- End-to-end call encryption on all three platforms with the chosen call service.
- Current Stripe Connect rules for direct charges per account type and country, and current provider pricing for every service.
- Rydit: how "verified driver" is stored, whether `bot/v1/authenticate` is protected somewhere outside the controller and route file, and Rydit's payment provider details (its `.env.example` references Square). Rydit's code was read at route/model level only.
- Behaviour of the current app on real devices (the audit did not test on devices either).

**Phase 3 re-tag (2026-12-11; owner: Fable only for important/hard tasks).** Fable: 3-04 (safe website reader: SSRF), 3-10 (order + reservation state machines), 3-13 (Stripe Connect design), 3-14 (Stripe build: money, webhooks, idempotency), 3-16 (admin foundation: auth, roles, audit). Opus: 3-01, 3-02, 3-03, 3-05, 3-06, 3-07, 3-08, 3-09, 3-11, 3-12, 3-15 (payment sheet follows 3-13/3-14's contract), 3-17, 3-18. Phase 3 work integrates on branch `phase/3` (cut from `phase/2`). Rydit (2-09..2-13) moved to after everything else, on the owner's approval only (local Rydit checkouts must be updated first).
