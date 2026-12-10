# Push notifications (1A-08)

Status: server side built in `feature/1a-08-push-server` (`app/Services/Push`, `app/Jobs/Push`), off by
default. The client (FCM SDK, permission prompt, notification handling) is 1A-10. The Firebase project and
Apple push key do not exist yet, so nothing here has been sent to a real device.

## 1. Shape

- One provider: Firebase Cloud Messaging, HTTP v1 (`POST /v1/projects/{id}/messages:send`), for Android,
  iOS (FCM hands over to APNs using the Apple key uploaded in Firebase) and web push (service worker).
- Push is a wake-up, not a transport. A push carries ids and a short text to show; the app fetches the
  real message over REST/socket (`docs/design/realtime.md`). A lost or collapsed push loses nothing.
- Sent only from queued jobs, never inside a request. With `QUEUE_CONNECTION=sync` outside local/testing
  the server skips push and logs `gocha.push.skipped_sync_queue` (same gate as Reverb in realtime.md).

## 2. Config

| Key | Default | Meaning |
|---|---|---|
| `GOCHA_PUSH_ENABLED` | `false` | Kill switch. Off: no job is queued, queued jobs send nothing. Token registration still works. |
| `GOCHA_PUSH_DRIVER` | `null` | `fcm`, `log` (one line per push, no text, no token) or `null`. |
| `FIREBASE_SERVICE_ACCOUNT_JSON` | empty | Path to the service-account file, or the file base64-encoded. Infisical only. Traded for a cached OAuth token by `google/auth`. |
| `FIREBASE_PROJECT_ID` | existing | Falls back to `project_id` inside the service account. |
| `GOCHA_PUSH_PRODUCTION_HOST` | `app.gocha.ai` | See below. |

**Staging must never push**: it holds a copy of real users. `PushSenderFactory` returns the FCM sender
only when all of these hold: switch on, driver `fcm`, `APP_ENV=production`, `APP_URL` host equals the
production host, service account present. The guard that matters is `APP_ENV=staging`, which
`deploy-to-contabo.sh` and `staging-refresh-db.sh` enforce (a `.env` copied whole from production would
pass the host check). `staging-refresh-db.sh` also refuses unless `GOCHA_PUSH_ENABLED=false` and empties
`device_push_tokens` after the copy.

Turning it on, after the client ships: service account in Infisical, driver `fcm`, queue on `redis` with
a worker, `GOCHA_PUSH_ENABLED=true`. Off: `GOCHA_PUSH_ENABLED=false`. Either way the change only takes
effect after `php artisan config:cache` and `php artisan queue:restart` (workers keep the old config).

## 3. Tokens: one row per (device, account)

Table `device_push_tokens`: `user_id`, `personal_access_token_id`, `device_id`, `platform`
(`ios|android|web`), `token`, `token_hash`, `app_version`, `last_seen_at`. Unique on `(device_id, user_id)`.
The token is not unique: an install has one FCM token, and every account signed in on it has its own row.

Each row is tied to the Sanctum token that registered it (foreign key, cascade; null for web cookie
sessions). Revoking, pruning or deleting that token deletes the row, and a row whose token has expired is
not pushed to. So sign-out works with no device id, and an expired session goes quiet. On rotation or
account switch the successor token takes the rows over when it is first used (`DeviceTokenService`).

| Event | What happens |
|---|---|
| Register / refresh | `PUT /api/me/push-token` `{deviceId, platform, token, appVersion?}`, bearer token of the account, 10 a minute. Upserts the row, ties it to the bearer token, sets `last_seen_at`. Returns `{pushToken: {deviceId, platform, appVersion, lastSeenAt}, pushEnabled}`. At most 20 rows per account; the longest unseen is evicted. |
| Remove | `DELETE /api/me/push-token` `{deviceId}` (or the header). Idempotent. |
| Sign-out | `POST /api/auth/logout` and `/auth/clear-session` delete the bearer token, and its rows go with it. With a device id in the request the row of that account on that device is removed too (web sessions, rows from an earlier token). Other accounts on the device keep theirs. |
| Account delete | `AccountDeletionService` removes every row of the user (and the foreign key cascades). |
| Unlink | `POST /api/accounts/unlink` with the device id removes the *other* account's row for this device, because the app drops that account from this device. Only if the two were linked. Other devices are untouched. |
| App data wiped | A token arriving under a new device id deletes every older row with that token, for all accounts: one token is one install, and whoever was signed in before is gone from it. |
| Dead token | FCM answers `UNREGISTERED` (404), or `INVALID_ARGUMENT` that names the token: every row with that token is deleted. |

`INVALID_ARGUMENT` is also FCM's answer to a malformed payload, so it only prunes when the error blames
`message.token`. `SENDER_ID_MISMATCH`, auth errors, 429 and 5xx never prune (a wrong service account must
not wipe the table); they are logged (`gocha.push.fcm_failed`, codes only) and dropped.

## 4. Who gets a push for a new message

Hook: `ChatRealtime::sendCreated`, after commit, next to the `message.created` event. It queues
`SendMessagePushes(messageIds)`. The job reads everything fresh when it runs. Not pushed to:

1. the sender (their other devices sync over the socket);
2. anyone in `UserBlock::hiddenUserIdsFor(sender)`, a block in either direction;
3. a member whose participant row `isMuted()` (a timed mute ends by itself);
4. an account with `notificationPreferences().messages` off;
5. an account with no token;
6. a message deleted before the job ran.

A broadcast list notifies nobody itself. Its recipients get the copy in their private chat, and that
copy is pushed like any other DM (the block rule applies there too).

## 5. What it says

| Case | Title | Body |
|---|---|---|
| DM | sender's chat name | preview |
| Group | group name | `Sender: preview` |
| Chat hidden or locked for the recipient, or `previews` off | `Gocha` | `New message` |

Preview: the text (cut at 160 characters); `Photo`; `Voice message`; the file name; `Offer: …`,
`Poll: …`, `Event: …` for group posts, `New post` when there is no title. In the hidden case no sender,
chat name or text appears anywhere in the request, and `data.contentHidden` is `1`. `sound` off makes the
push silent. Text was already through `ContentFilter` when it was stored.

`data` (strings, ids only): `type=message, accountId, conversationId, messageId, sequence, contentHidden,
badge`. **`accountId` is the account the push is for**: on tap the app switches to it, then opens the chat.

## 6. Collapse, rate, badge

- Collapse key `a{accountId}c{conversationId}`: a newer push for the same chat and account replaces the
  older notification. Android: `notification.tag` (not `collapse_key`: FCM keeps only four collapse keys
  for an offline device and would drop other chats). iOS: `apns-collapse-id` plus `thread-id` for
  grouping. Web: `Topic` header and `notification.tag`.
- Rate: one chat is pushed to one account at most once per 5 seconds (`gocha.push.collapse_seconds`).
  The first message goes out at once. Messages inside the window are held, and one delayed job
  (`SendTrailingConversationPush`) pushes the newest when the window closes, unless the chat was read.
- Batching: one job per send (a group message or a whole broadcast fan-out). Tokens, preferences and
  blocks load once; several messages of one chat for one account become one push; requests to FCM run
  25 at a time (v1 has no multi-token call). A chat with more than 100 members is split into one job
  per 100, so no job outlives its 60 s timeout and a retry repeats one part at most.
- Badge: one number per install, so it is the unread count of all accounts registered with the same
  push token (not the same device id, which the client chooses). iOS `aps.badge`, Android
  `notification_count`, and `data.badge` for the web app.
- Jobs carry ids only (`messageIds`, or `userId, conversationId, fromMessageId`), so neither Redis nor
  `failed_jobs` holds message text. 3 tries (5 s, 30 s). Works on `redis`; inline under `sync` in tests.

## 7. Notification vs data messages

Every platform gets a **notification message with the data block**. The system shows it with no app code
running, which is the only thing that works after a force-quit on iOS and on aggressive Android phones.

| Platform | Sent | Why not data-only |
|---|---|---|
| iOS | alert via APNs, `mutable-content: 1`, priority 10 | Background (data-only) pushes are throttled by iOS and not delivered to a force-quit app. |
| Android | notification + data, priority HIGH, channel `messages` or `messages_silent` | Data-only needs the app to build every notification and is not delivered to a force-stopped app. |
| Web | `webpush.notification` + `fcm_options.link` (`/?account=…&conversation=…`) | A push that shows nothing makes the browser revoke the permission. |

Accepted for now: no inline reply, and a notification is not cleared when the chat is read elsewhere.

## 8. Limits to tell the client

- **iOS web push works only for a site added to the Home Screen** (iOS 16.4+), and permission can only
  be asked from a tap inside that installed web app. Safari tabs on iPhone get no push. Not fixable.
- APNs keeps one pending notification per app for an offline iPhone; FCM keeps up to 100 pending
  messages per Android device. After a long offline period the app must sync, not trust the tray.

## 9. What the client (1A-10) must build

1. Add the FCM SDK (native) and Firebase web messaging with a service worker and VAPID key (web).
   Needs `google-services.json`, `GoogleService-Info.plist`, the APNs key uploaded to Firebase, and the
   iOS Push Notifications capability and entitlement.
2. Create a `deviceId` once per install (a UUID; 8 to 128 of `A-Z a-z 0-9 . _ : -`), keep it across
   sign-outs, send it as `X-Gocha-Device-Id` on logout, clear-session and unlink. Register with the
   bearer token (not a cookie) on native.
3. Ask for permission at a sensible moment (Android 13+: `POST_NOTIFICATIONS`); show the Settings switches on native.
4. After permission, on every launch (at most daily) and on `onTokenRefresh`: `PUT /api/me/push-token`
   **once per signed-in account**, each with that account's bearer token.
5. Android: create the channels `messages` (sound) and `messages_silent` (no sound).
6. On tap (and cold start from a tap): read `accountId`, switch to that account if it is not active,
   open `conversationId`. If the account is no longer on the device, open the chat list. For
   `contentHidden=1` respect the chat lock before showing the chat.
7. Foreground: no system notification for the open chat (the socket delivered it). Set the app badge
   from the real unread count when the app opens or a chat is read.
8. A launch from a push before the first unlock cannot read the Keychain: "no accounts" then must not
   be treated as signed out (`docs/design/auth-tokens.md`).
