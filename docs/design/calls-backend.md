# Call backend (1B-02)

Status: built on `phase/1b`, off by default (`GOCHA_CALLS_ENABLED=false`). Server side only: there is no
call client yet, no ringing push is sent, and the provider choice (1B-01 spike) is not final. Nothing here
has carried a real call.

Code: `app/Services/Calls`, `app/Http/Controllers/Api/CallController.php` and `CallWebhookController.php`,
`app/Events/Calls`, `app/Jobs/Calls`, `app/Models/Call.php` and `CallParticipant.php`.
Tests: `tests/Feature/CallTest.php`, `tests/Feature/CallWebhookTest.php`, `tests/Feature/CallE2eeTest.php`.

## 1. Shape

- The API server does signalling only: who is calling whom, who answered, when it ended. Audio and video
  go through a call service behind the `CallMediaProvider` interface. The server hands out a short-lived
  join token and listens to the provider's webhooks.
- The database is the source of truth, as in `realtime.md`. Socket events and (later) pushes are fast
  paths. A client that lost an event reads `GET /api/calls/{id}` or
  `GET /api/conversations/{id}/calls/active`.
- Calls exist in 1:1 chats and groups. A broadcast list cannot be called.

## 2. Config

| Key | Default | Meaning |
|---|---|---|
| `GOCHA_CALLS_ENABLED` | `false` | Kill switch. Off: every call endpoint answers `404 CALLS_DISABLED` except `POST /calls/{id}/leave` and the webhook, which stay open so a live call can always end. The sweep (and any `ExpireCallRing` or `EndDroppedParticipant` job that runs) closes every live call with end reason `disabled`, so nobody stays blocked by `ALREADY_IN_CALL`. |
| `GOCHA_CALLS_PROVIDER` | `null` | `livekit` or `null`. `null`: signalling works, the join object has no token and no URL, every webhook is refused. |
| `LIVEKIT_URL` | empty | `wss://…`, returned to the app with each join token. |
| `GOCHA_CALLS_E2EE` | `false` | End-to-end media encryption for new calls (section 12). Leave it off until the real-device tests in section 12 pass: turning it on is the owner's decision. |
| `LIVEKIT_API_KEY`, `LIVEKIT_API_SECRET` | empty | Infisical only. The secret must be 32 characters or longer (HS256 needs a 256-bit key). A LiveKit dev server started with `--dev` uses the 6-character secret `secret` and is refused; start it with your own key. |

A provider that is named but not fully configured falls back to `null` and logs
`gocha.calls.livekit_refused`.

Fixed values in `config/gocha.php` (`calls`): ring timeout 45 s, join token 60 s, reconnect grace 15 s,
a call still open after 12 h is closed (4 h with the `null` provider, see section 8), at most 8 in a
group call that starts: the caller plus the members who are actually rung (hidden and busy members do not
count; 8 from the 1B-10 load test, Q6, see `calls-load.md`), the sweep checks calls answered 2 min ago or more
against the provider, at most 100 a run (section 8), 10 call starts, 120 call actions and 120 call reads a
minute per user, 6000 webhooks a minute per address (the signature is the real gate; a low limit would
drop events that end calls).

`GET /api/meta` gains `calls: {enabled}` so the apps can hide the call buttons.

After changing any of these: `php artisan config:cache` and `php artisan queue:restart`.

## 3. Tables

`calls`: `conversation_id`, `initiator_user_id`, `kind` (`audio|video`), `state`, `end_reason`,
`room_name`, `active_conversation_id`, `started_at`, `answered_at`, `ended_at`, and since 1B-07 `e2ee`
(boolean, fixed when the call is created) and `e2ee_key` (the media key, encrypted, NULL once the call is
over; section 12).

`call_participants`: `call_id`, `user_id`, `state`, `reason`, `active_user_id`, `accepted_device`,
`joined_at`, `left_at`, `provider_session_id` (the provider's id of the user's current visit to the room,
LiveKit `participant.sid`; hidden), `provider_left_at` (when the provider said that visit left; cleared by
a new join). Unique on `(call_id, user_id)`.

Two rules are enforced by the database, not only by code. MariaDB has no partial unique index, so each
rule is a nullable column with a unique index (any number of NULLs is allowed):

- **One live call per conversation.** `calls.active_conversation_id` equals `conversation_id` while the
  call is ringing or active and is NULL once it is over.
- **One call per user at a time.** `call_participants.active_user_id` equals `user_id` while that user is
  in a live call (the caller from the start, a callee from accept) and is NULL otherwise.

`room_name` is `gc_` plus 32 random characters. It is hidden on the model and only leaves the server
inside a join object.

Deleting a conversation or a user cascades to their calls and rows.

## 4. State machine

Call: `ringing → active → ended`, or `ringing → missed | declined | cancelled`. Only `ringing` and
`active` are live. The other four are final and never change again.

Participant: `invited | ringing | accepted | declined | missed | left`.
`invited` means "may join, was not rung": a group member with a block between them and the caller, or a
member who was added to the group after the call started.

| Action | Who | Effect |
|---|---|---|
| start | a member of the chat | Call `ringing`. Caller `accepted`, the others `ringing`. |
| accept | someone rung, or any group member while the call is live | Participant `accepted`. The first accept makes the call `active`. |
| decline | a callee who is being rung | Participant `declined`. 1:1: call `declined`. Group: the call ends only when nobody is still ringing (`declined` if everyone said no, `missed` if some were busy). |
| cancel | the caller, while ringing | Call `cancelled`. Everyone still ringing: `missed` (`cancelled`). |
| leave | someone in the call | Participant `left`. 1:1: call `ended`. Group: `ended` when the last one leaves. The caller leaving while it still rings is a cancel. |
| ring timeout (45 s) | job or sweep | Call still ringing: `missed` (`timeout`). Group call already answered: the members still ringing become `missed`, the call goes on, and they can still join. |
| busy | at start | A callee who is in another call is recorded `missed` (`busy`) and not rung. If nobody can be rung the call is created already `missed` (`busy`): `201`, `join: null`. |
| room closed | webhook `room_finished` | `active → ended`, `ringing → cancelled`, reason `room_finished`. Intended while ringing too: the room only closes when the caller's connection was gone longer than its empty or departure timeout, so nobody is left to answer to. |
| dropped | webhook `participant_left` / `participant_connection_aborted`, then the grace | The same as that user calling leave, once 15 s pass without a new join (section 7). |
| stale | sweep | A call live for more than 12 h (4 h with the `null` provider) is closed (`stale`). |
| switched off | sweep or job, while `GOCHA_CALLS_ENABLED=false` | Every live call: `active → ended`, `ringing → cancelled`, reason `disabled`. |
| blocked | `POST /api/blocks` | A live 1:1 call between the two: `active → ended`, `ringing → cancelled`, reason `blocked`. |
| user disabled | web admin, `UserDisableService` (3-17) | After the commit, `CallService::endForDisabledUser`: each live call the user is in, as if they hung up (reason `hangup`): a 1:1 call ends and its room is deleted, a group call goes on and they are removed from the room. Calls that only ring for them run to the ring timeout. Call events are never sent to a disabled user (`CallRealtime::send`). |

When a call reaches a final state: everyone still ringing becomes `missed`, everyone in the call becomes
`left`, both "live" columns are cleared, and the call-log message (section 9) is written, all in the same
transaction.

When a call reaches a final state for any reason except `room_finished`, the room is deleted at the
provider after commit, which disconnects everyone still in the media (a failure is logged and never
blocks the end).

Blocks. 1:1: a block in either direction refuses the start, the accept and a new token with
`403 USER_BLOCKED`. A block made while a 1:1 call is live ends it: `SafetyController::block` calls
`CallService::endForBlock` once, inside a `try` that reports and never fails the block. Group: members with a block between them
and the caller are not rung, get no events and are not listed to others; they are still group members and
can join an ongoing call.

Business chats (3-02, gate added in the 3-17 review). `start` applies
`BusinessChatService::assertCustomerCanSend`: the customer cannot call a business that is gone, not
approved (a suspended one included) or has chat turned off (`403 BUSINESS_CHAT_UNAVAILABLE`, the same answer
as a message). The owner can always call the customer back. The app shows its generic "call failed" for
this code; it never signs anyone out.

### How races are settled

Every action runs in one transaction that first takes the row lock of the call
(`SELECT … FOR UPDATE`), and every state change is a conditional update
(`UPDATE … WHERE state = <expected>`) whose affected-row count is checked. So two actions on one call
run one after the other, and the second sees what the first did.

| Race | Result |
|---|---|
| Two devices of one user accept | The first is in the call. The second gets `409 CALL_ANSWERED_ELSEWHERE` and no token. The first device repeating its request gets its token again (same `accepted_device`). |
| Accept vs caller cancel | Accept first: cancel gets `409 CALL_ALREADY_ACCEPTED` (the caller then uses leave). Cancel first: accept gets `409 CALL_ENDED` with `state: cancelled`. |
| Decline vs accept (1:1) | Decline first: accept gets `409 CALL_ENDED` (`declined`). Accept first: decline gets `409 CALL_ALREADY_ACCEPTED`. |
| Timeout vs accept | Timeout first: accept gets `409 CALL_ENDED` (`missed`). Accept first: the timeout does nothing. |
| Both sides start at once | One call is created. The other start gets `409 CALL_IN_PROGRESS` with the `callId` to answer. |
| One user answers two calls at once | One accept wins; the other gets `409 ALREADY_IN_CALL`. |
| Both hang up at once | Ended once, one call-log message. |

Lock order: the conversation row (start only), then the call row, then participant rows, then the
conversation row again for the call-log message. Transactions retry up to three times on a deadlock.

Device identity for "answered elsewhere": `X-Gocha-Device-Id` (or `deviceId` in the body) when the app
sends one, otherwise the id of the Sanctum token, otherwise the word `session` (web cookie sessions).
Cookie sessions that send no device id therefore all count as one device, and a token id changes when the
token rotates, so the call client must always send its device id.

Group ringing: one device declining and another accepting a moment later both succeed in order (declined,
then joined), because joining an ongoing group call after saying no is allowed.

## 5. API

All under `auth:sanctum`. Only members of the conversation (`Conversation::allowsParticipant`) get
anything; everyone else gets 403.

| Route | Returns |
|---|---|
| `POST /api/conversations/{id}/calls` `{kind?: audio\|video}` | `201 {call, join}` |
| `POST /api/calls/{id}/accept` | `{call, join}` |
| `POST /api/calls/{id}/decline` | `{call}` |
| `POST /api/calls/{id}/cancel` | `{call}` |
| `POST /api/calls/{id}/leave` | `{call}` |
| `POST /api/calls/{id}/token` | `{call, join}`: a fresh join token after a dropped connection |
| `GET /api/calls/{id}` | `{call}` |
| `GET /api/calls?limit&cursor` | `{calls, paging: {limit, hasMore, nextCursor}}`, newest first |
| `GET /api/conversations/{id}/calls/active` | `{call}` or `{call: null}` |

`call`: `id, conversationId, kind, state, endReason, initiatorUserId, isOutgoing, startedAt, answeredAt,
endedAt, durationSec, myState, participants[{userId, name, state, reason, joinedAt, leftAt}]`.

`join`: `provider, url, room, identity, token, canPublish, expiresAt, e2ee`. Only the start, accept and
token responses carry it, and only for the user who is then in the call. The identity is the user id.
`e2ee` is `null` for a plain call and `{key, keyIndex}` for an encrypted one (section 12).

`POST /calls/{id}/token` is for reconnecting: the same rules as accept (still a member, no block in a 1:1
chat, the call ringing or active), and only for an `accepted` participant from the device that answered
(`409 CALL_ANSWERED_ELSEWHERE` from another one, `409 CALL_NOT_JOINED` before answering,
`409 CALL_ENDED` after the end). The caller counts as accepted while it rings.

Who sees what:
- `GET /calls/{id}` and `GET /conversations/{id}/calls/active`: any current member of the conversation
  (`allowsParticipant`), including members who were not rung. The participant list hides `invited` rows
  from everyone but their own user, so a block is not revealed. The room name never appears.
- `GET /calls`: only calls the user was rung for or took part in, in chats they are still listed in.

Error codes (all with the usual error body, plus `callId`, `state`, `endReason` where they help):
`CALLS_DISABLED` 404, `FORBIDDEN` 403, `USER_BLOCKED` 403, `BUSINESS_CHAT_UNAVAILABLE` 403 (business chat only), `CALL_NOT_SUPPORTED` 422,
`CALL_NO_PARTICIPANTS` 422, `CALL_GROUP_TOO_LARGE` 422, `CALL_UPDATE_REQUIRED` 426 (section 12), and 409
for `CALL_IN_PROGRESS`, `ALREADY_IN_CALL`, `CALL_ANSWERED_ELSEWHERE`, `CALL_ALREADY_ACCEPTED`, `CALL_ENDED`,
`CALL_NOT_RINGING`, `CALL_NOT_JOINED`, `CALL_INVALID_ACTION`, `CALL_ENCRYPTION_UNAVAILABLE` (section 12).

`ALREADY_IN_CALL` carries the user's current live call, `{callId, conversationId, state}`, so the app can
take them back to it or hang it up (empty only if that call is not committed yet).

Repeating decline, cancel or leave is harmless (200 with the current call).

History holds calls the user was rung for or took part in, in chats they are still a member of.

Rate limits: the call routes are outside the shared 60-a-minute `api` limit, so a chat that polls cannot
stop someone answering or hanging up. The three GET routes have `calls-read` (120 a minute per user); the
POST actions (accept, decline, cancel, leave, token, start) have `calls-signal` (120 a minute per user)
and start also `calls-start` (10 a minute per user). The webhook has `calls-webhook` (6000 a minute per
address).

## 6. Events

Sent after commit on `private-user.{id}`, like the chat events. A failed broadcast is reported and never
fails the request.

Audience: participants who were rung or joined and are still members of the conversation. `invited`
members hear nothing.

Call fields in every event except `call.participant`:
`{callId, conversationId, kind, state, endReason, initiatorUserId, at}`.

| Event | Extra fields | Sent to |
|---|---|---|
| `call.ringing` | | callees being rung, and the caller (other devices) |
| `call.accepted` | `byUserId`; `deviceId` only in the accepting user's own copy | the accepting user always (other devices stop ringing: compare `deviceId`); everyone else on the first answer |
| `call.declined` | `byUserId` | the decliner always; everyone when the decline ended the call |
| `call.cancelled` | `byUserId` (null when a closed room ended it) | everyone |
| `call.missed` | `reason` | everyone when the call was missed; only the users concerned when the call goes on (`state` is then `active` or `ringing`: stop ringing) |
| `call.ended` | `byUserId`, `durationSec` | everyone |
| `call.participant` | `{callId, conversationId, userId, state, reason, callState, at}` | everyone, when one participant changes and the call goes on |

Ids and states only. No token, no room name, no names, no media key. When the call ends there is one final event, not
one per participant.

## 7. Provider and webhook

`CallMediaProvider`: `name()`, `mintJoinToken(room, identity, displayName, ttlSeconds, canPublish)`,
`createRoom(room, maxParticipants, emptyTimeoutSeconds)`, `deleteRoom(room)`,
`removeParticipant(room, identity)`, `parseWebhook(body, authorization)`. The three room calls never
throw; the null provider does nothing. `LiveKitMediaProvider` and `NullMediaProvider` implement it;
`CallMediaProviderFactory` picks one. Swapping the provider means one new class.

LiveKit needs no SDK on the server. Both directions are HS256 JWTs made with the API key and secret
(`firebase/php-jwt`):

- Join token: `iss` = API key, `sub` = user id, `name`, `exp` = now + 60 s, and a `video` grant with
  `room`, `roomJoin`, `canPublish`, `canPublishData`, `canPublishSources: ["microphone", "camera"]`,
  `canSubscribe`. Never an admin grant. The 60 s is the time to join; LiveKit refreshes a connected
  client itself. A client that drops asks `POST /calls/{id}/token`.
- Rooms: `CallService::start` calls `createRoom` after commit and before the first token is returned,
  with `max_participants` 2 for a 1:1 call and the group cap for a group, and `empty_timeout` = ring
  timeout + 15 s. If it fails, the first join opens the room with LiveKit's defaults. A call that ends
  calls `deleteRoom`.
- Room calls use the RoomService Twirp API, `POST {LIVEKIT_URL with wss→https}/twirp/livekit.RoomService/
  CreateRoom|DeleteRoom|RemoveParticipant|ListParticipants`, with a 60 s admin token made on the server (`roomCreate`, or
  `roomAdmin` for that one room) that never leaves it. Timeouts 2 s connect, 3 s total; a failure is
  logged as `gocha.calls.livekit_api_failed` and changes nothing in our state. A `RemoveParticipant` answered
  404 `not_found` (they already left) is success and is not logged.

`POST /api/calls/webhook/{provider}` (no session; 404 for any name except the configured provider; open
while calls are switched off, so ending events still land):

- LiveKit sends a JWT in `Authorization` whose `sha256` claim is the base64 SHA-256 of the body. The
  server checks the signature, expiry, `iss` = our API key and the body hash against the raw bytes.
  Anything else answers `401 WEBHOOK_SIGNATURE_INVALID` and changes nothing.
- Each event `id` is handled once: after handling, the id is kept in the cache for 24 h and a repeat
  answers `{ok: true, changed: false}` without touching anything.
- `room_finished`: ends the call (section 4).
- `participant_joined` for someone `accepted` in a live call: their `sid` becomes `provider_session_id`
  and any pending drop (`provider_left_at`) is cleared. For any other identity (declined, left, never
  rung, a stranger, or the call is over): the server calls `removeParticipant`, because their token
  outlived their place.
- `participant_left` and `participant_connection_aborted` (treated the same). A reconnect, and a second
  device with the same identity, is a leave of the old `sid` and a join of a new one about 0.1 s later
  (measured in the 1B-01 spike), so:
  - ignored while the call still rings (a dropped caller connection must not cancel the call);
  - once a join was seen, ignored unless its `sid` is the stored one;
  - before any join was seen, ignored when it happened before the answer (a late leave from the
    caller's ringing phase) or before the user's latest accept;
  - otherwise `provider_left_at` is set and `EndDroppedParticipant` is queued 15 s later; the sweep is the
    fallback. When it runs and there was no newer join, the user leaves the call as if they had called
    leave (a 1:1 call ends, reason `hangup`).
- Other events and unknown rooms: `200`, nothing changes.
- Every branch checks the current state first, so a late webhook answers `{ok: true, changed: false}`.
- Webhooks are handled inline (a few short queries, plus at most one 3 s RoomService call for a removal).
  Joins are applied in the order they arrive; a join of an old `sid` that arrives after the new one
  would make the old one current (not handled; the event id dedupe covers repeats).

In the LiveKit project, set the webhook URL to `https://app.gocha.ai/api/calls/webhook/livekit` with the
same API key.

## 8. Timeouts

- When a call starts, `ExpireCallRing` is queued with a 45 s delay. It carries the call id only and
  decides from the database, so it is safe early, late or twice.
- `gocha:calls-sweep` runs every minute from the scheduler: it ends rings that are past the timeout,
  ends dropped participants past the 15 s grace, and closes calls open for more than 12 h. It is the
  safety net for a lost job and the only timeout while the queue is `sync` (there the job runs at once,
  finds the call not due and does nothing). With only the sweep a ring can last up to about 105 s and a
  drop about 75 s.
- **Reconcile (lost webhooks).** LiveKit drops webhooks when this API is slow (1B-10: 273 of 499 in the
  group runs). So each sweep, before the steps above and only with the LiveKit provider, asks
  `ListParticipants` for every `active` call answered at least `reconcile_after_seconds` (120) ago, at
  most `reconcile_per_run` (100) calls in random order:
  - LiveKit answers 404 `not_found` (no such room): the call ends, reason `room_finished`.
  - An accepted participant who is in the room: their session id is recorded and a pending drop
    (`provider_left_at`) is cleared (a lost `participant_joined`).
  - One who is not, and answered more than 120 s ago: `provider_left_at` is set to the poll time. The
    dropped-participant step ends it once the grace is over, which in practice is the next sweep, after
    a second poll that did not see them come back. They leave through `leaveLocked` (a 1:1 call ends
    `hangup`, a group call goes on and they are removed from the room). No job is queued for this.
  - The room exists but is empty and every accepted participant was already gone for longer than the
    grace: the call ends, reason `room_finished`.
  - A row touched after the poll started (a webhook, an accept) is left alone that run.
  - Any other answer (an error, a timeout, a 404 that is not LiveKit's `not_found`, a body that is not
    JSON) changes nothing; after three failures in a row the rest of the calls wait for the next run.
    One call that throws is reported and never stops the sweep. Tests: `CallReconcileTest`.
- **Gate: calls must not be switched on before the queue worker runs** (the same gate as Reverb and
  push). Without it the ring timeout and the reconnect grace depend on the minute sweep alone.
- With the `null` provider there is no media and no webhook, so nothing ever says that someone left.
  Rule: with that provider, a call live 4 h after it started is closed as `stale`
  (`max_call_minutes_without_provider`). With LiveKit the limit stays 12 h, because `room_finished` and
  `participant_left` end calls normally.
- While calls are switched off the sweep only closes every live call (`disabled`), and both jobs close
  their call the same way when they run.

## 9. Call log in the chat

When a call is over the server writes one message of type `call` in the conversation, sent by the
caller, with no body. `metadata.call` holds `{id, kind, state, endReason, durationSec}`.

- Message payload: the usual fields, `text` = `Voice call`, `Video call`, `Missed voice call` or
  `Missed video call` (so app builds that do not know the type show a plain text bubble), plus
  `call: {id, kind, state, endReason, durationSec, initiatorUserId}` for the new client to draw from.
- It arrives like any message (`message.created`, sequence, list preview).
- Unread count goes up only for people who missed the call.
- It does not trigger a message push. Ringing and missed-call notifications belong to the call push.
- A client cannot send type `call`.

## 10. Push seam

`CallPushService::ringing(Call, userIds)` is the one place ringing pushes will leave from. It is called
after commit with the callees that are rung. Today it only writes the log line
`gocha.calls.push.ringing_not_sent` (ids and counts).

## 11. Left for later tasks

- **1B-03 / 1B-04:** build the VoIP push (APNs, needs a PushKit token type next to the FCM token in
  `device_push_tokens`) and the Android high-priority data message inside `CallPushService::ringing`,
  through `PushSender` with its gates. Add a "stop ringing" push for cancel, timeout and answered
  elsewhere at the same points where `CallRealtime` sends `call.cancelled`, `call.missed` and
  `call.accepted`. Decide whether mute and notification preferences silence a ring. Missed-call
  notification.
- **1B-05:** done (1:1 client in `mobile/gocha-app/src/calls/`, see PROJECT_KNOWLEDGE "Calls client").
  It reads `calls.enabled`, sends `X-Gocha-Device-Id` on every call request, answers the `callId` of a
  `409 CALL_IN_PROGRESS` and calls leave on hang-up. A local run against LiveKit 1.14 delivered
  `participant_left` and `room_finished` webhooks that this server verified (200).
- **1B-06:** done on the client. The group cap (`max_group_participants`) is counted at start (the caller
  plus the members rung) and, since 1B-06, again on accept: a group call that already has that many
  `accepted` participants refuses one more joiner with `422 CALL_GROUP_TOO_LARGE` ("This call is full."),
  so late joiners and members added after the start cannot pass the room's provider cap. Not built:
  `canPublish: false` tokens for listeners. Since 1B-10 the cap is 8 (`calls-load.md`, Q6).
- **Removing someone from a group call** (a removal from the group, an admin kick, a block inside the
  group): it must go through `CallService::leaveLocked` under the call lock, so the state, the live
  column and the events stay right, and then call `removeParticipant` after commit, so their media
  connection is cut. There is no such path yet.
- **1B-07:** done, off by default: section 12.
- **Ops:** LiveKit project and keys in Infisical, webhook URL, scheduler and queue worker running.

## 12. End-to-end media encryption (1B-07)

Built, **off by default** (`GOCHA_CALLS_E2EE=false`). Transport encryption (DTLS-SRTP) is always on and
does not depend on this.

**What it is.** LiveKit shared-key encryption: every participant of one call encrypts and decrypts media
frames with the same key, so LiveKit and the network only carry ciphertext.
**What it is not.** This server makes the key and holds it while the call is live. Do not describe it as
"only the participants can read it"; the app says "Encrypted" and nothing more. Closing that gap needs
per-device keys (L-01).

**Server rules**

- `calls.e2ee` is set when the call is created, from `GOCHA_CALLS_E2EE`, and never changes: switching the
  config does not touch a live call.
- An encrypted call gets a key at creation: 32 random bytes (`random_bytes`), kept as base64 text in
  `calls.e2ee_key` through Laravel's `encrypted` cast (AES-256 with `APP_KEY`), so a database dump has
  ciphertext only. The column is `hidden` on the model. A call that is created already over (everyone
  busy) gets no key.
- The key leaves the server in one place: `join.e2ee = {key, keyIndex: 0}`, added in
  `CallService::joinToken`, which only answers a user whose participant row is `accepted` in a live call.
  So it is only in the start, accept and token responses, next to the join token, and under the same
  checks (member of the chat, no block, answered on this device).
- It is never in the `call` object, `GET /calls`, `GET /calls/{id}`, `GET …/calls/active`, a `call.*`
  event, the call-log message, a log line or the ringing-push seam. `CallE2eeTest` checks each.
- `CallService::finish` sets `e2ee_key` to NULL in the same update that ends the call, whatever ended it
  (hang-up, cancel, decline, timeout, webhook, sweep, block, calls switched off).
- An encrypted call whose key is missing gives no token: `409 CALL_ENCRYPTION_UNAVAILABLE`.
- No rotation. Someone who leaves a group call keeps the key they had; the server removes them from the
  room and gives them no new token, so they receive no media. `APP_KEY` must not change while calls are
  live (the key could not be read; those calls answer `CALL_ENCRYPTION_UNAVAILABLE`).

**Old builds: the capability header.** Builds with 1B-07 send `X-Gocha-Call-E2EE: 1` on every call request.
While a call is encrypted, start, accept and token refuse a request without it with
`426 CALL_UPDATE_REQUIRED` ("Update Gocha to use calls."), before any state changes: no call is created,
nobody is rung, an accept does not answer and does not stop the ring on the user's other devices.
Decline, cancel, leave and the reads never need the header. Someone who is not in the chat still gets 403.

- Start checks the header only when `GOCHA_CALLS_E2EE` is on; accept and token check it against the call's
  own flag.
- A build from before 1B-07 shows "Call couldn't connect" for that answer (it does not know the code). Its
  incoming ring then runs to the timeout and is recorded as missed. So before turning encryption on, every
  build in use should be a 1B-07 build. No released build has calls yet, so today that is every build.

- Accept checks that the key can be read before it changes anything: an encrypted call whose key is
  unreadable or missing answers `409 CALL_ENCRYPTION_UNAVAILABLE` and stays ringing for the user.
- The token request (`rejoin`) holds no lock, so `joinToken` reads the call again from the database and
  refuses one that is no longer live or has lost its key.

**Client** (`mobile/gocha-app/src/calls/media/`): PROJECT_KNOWLEDGE "Calls client". It joins encrypted or
not at all, and a call it joined encrypted is never rejoined in the clear. On iOS and Android the first
frames of a track may still go out unencrypted (`calls.md` section 4): not proven fail-closed there.
A remote participant who publishes plain tracks only clears the "Encrypted" label; the capability header
keeps old builds out.

**Before `GOCHA_CALLS_E2EE=true` in production** (owner decision):

1. Real devices, both directions, audio and video: iPhone ↔ Android, iPhone ↔ web, iPhone ↔ iPhone,
   Android ↔ web. Sending from an iPhone is the direction of the open bug
   `livekit/react-native-webrtc#88` (black video on a Samsung receiver) and has never run here. Include
   one Samsung phone.
2. Safari on macOS and on iOS (never run; the web client needs `RTCRtpScriptTransform`).
3. A group call of three or more across the platforms, with a late joiner.
4. During an encrypted call: camera off and on, flip camera, mute, a Wi-Fi ↔ mobile switch (new token,
   same key), the audio-only fallback, app to background and back.
5. On the production host: the web bundle serves `/assets/livekit-client.e2ee.worker-*.js` as JavaScript
   (and any CSP added later allows same-origin workers), the 1B-07 migration has run on the production
   MariaDB (it has only run on SQLite and a local MariaDB), `APP_KEY` is stable.
6. Against LiveKit Cloud, not only a local server.
7. Verify on real iOS and Android that the first packets are ciphertext (packet capture). `RNE2EEManager`
   attaches the sender cryptor on `LocalTrackPublished` and `RNKeyProvider` uses
   `discardFrameWhenCryptorNotReady=false`, so the first frames may be plain. If they are: publish muted
   and enable the track only after the cryptor exists.
8. If any platform fails: leave the flag off. Calls stay transport-encrypted and the app shows no
   "Encrypted" label.

## 13. Not verified

- No real call, client or device has used this.
- LiveKit: a local `livekit-server` 1.14 accepted a minted join token (`/rtc/validate`) and refused one
  signed with another secret. The webhook signature format follows LiveKit's documented scheme and is
  tested only against tokens made in our tests, not a webhook sent by LiveKit.
- Reconnects: the 1B-01 spike measured that LiveKit sends `participant_left` then `participant_joined`
  with a new `sid`; the sid check and the 15 s grace are built on that. Not yet run end to end against
  this server.
- The RoomService calls (create, delete, remove, list participants) are tested against `Http::fake` only, not a LiveKit
  server.
- Encryption (section 12): ran web ↔ web only (headless Chromium, 1:1 and a 3-person group, local
  LiveKit 1.14). Not run with this server and this app: Android, iOS, Safari, Firefox, LiveKit Cloud. The
  1B-07 migration ran on SQLite only, not MariaDB.
- MariaDB: the migration, its rollback and the call tests were run on a local MariaDB 10.11, and the
  races in section 4 were run with real parallel processes there (150 rounds each, one winner every
  time). Not run on the production server or its exact version. CI runs SQLite only.
