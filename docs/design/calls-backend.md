# Call backend (1B-02)

Status: built on `phase/1b`, off by default (`GOCHA_CALLS_ENABLED=false`). Server side only: there is no
call client yet, no ringing push is sent, and the provider choice (1B-01 spike) is not final. Nothing here
has carried a real call.

Code: `app/Services/Calls`, `app/Http/Controllers/Api/CallController.php` and `CallWebhookController.php`,
`app/Events/Calls`, `app/Jobs/Calls`, `app/Models/Call.php` and `CallParticipant.php`.
Tests: `tests/Feature/CallTest.php`, `tests/Feature/CallWebhookTest.php`.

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
| `GOCHA_CALLS_ENABLED` | `false` | Kill switch. Off: every call endpoint, the webhook included, answers `404 CALLS_DISABLED`; the sweep does nothing. |
| `GOCHA_CALLS_PROVIDER` | `null` | `livekit` or `null`. `null`: signalling works, the join object has no token and no URL, every webhook is refused. |
| `LIVEKIT_URL` | empty | `wss://…`, returned to the app with each join token. |
| `LIVEKIT_API_KEY`, `LIVEKIT_API_SECRET` | empty | Infisical only. The secret must be 32 characters or longer (HS256 needs a 256-bit key). A LiveKit dev server started with `--dev` uses the 6-character secret `secret` and is refused; start it with your own key. |

A provider that is named but not fully configured falls back to `null` and logs
`gocha.calls.livekit_refused`.

Fixed values in `config/gocha.php` (`calls`): ring timeout 45 s, join token 600 s, a call still open after
12 h is closed, at most 32 members in a group that is called (placeholder until the 1B-10 load test),
10 call starts and 120 call requests a minute per user, 600 webhooks a minute per address.

`GET /api/meta` gains `calls: {enabled}` so the apps can hide the call buttons.

After changing any of these: `php artisan config:cache` and `php artisan queue:restart`.

## 3. Tables

`calls`: `conversation_id`, `initiator_user_id`, `kind` (`audio|video`), `state`, `end_reason`,
`room_name`, `active_conversation_id`, `started_at`, `answered_at`, `ended_at`.

`call_participants`: `call_id`, `user_id`, `state`, `reason`, `active_user_id`, `accepted_device`,
`joined_at`, `left_at`. Unique on `(call_id, user_id)`.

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
| room closed | webhook `room_finished` | `active → ended`, `ringing → cancelled`, reason `room_finished`. |
| stale | sweep | A call live for more than 12 h is closed (`stale`). |

When a call reaches a final state: everyone still ringing becomes `missed`, everyone in the call becomes
`left`, both "live" columns are cleared, and the call-log message (section 9) is written, all in the same
transaction.

Blocks. 1:1: a block in either direction refuses the start and the accept with `403 USER_BLOCKED`
(checked again at accept, so a block made while it rings holds). Group: members with a block between them
and the caller are not rung, get no events and are not listed to others; they are still group members and
can join an ongoing call.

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
| `GET /api/calls/{id}` | `{call}` |
| `GET /api/calls?limit&cursor` | `{calls, paging: {limit, hasMore, nextCursor}}`, newest first |
| `GET /api/conversations/{id}/calls/active` | `{call}` or `{call: null}` |

`call`: `id, conversationId, kind, state, endReason, initiatorUserId, isOutgoing, startedAt, answeredAt,
endedAt, durationSec, myState, participants[{userId, name, state, reason, joinedAt, leftAt}]`.

`join`: `provider, url, room, identity, token, canPublish, expiresAt`. Only the start and accept
responses carry it, and only for the user who is then in the call. The identity is the user id.

Error codes (all with the usual error body, plus `callId`, `state`, `endReason` where they help):
`CALLS_DISABLED` 404, `FORBIDDEN` 403, `USER_BLOCKED` 403, `CALL_NOT_SUPPORTED` 422,
`CALL_NO_PARTICIPANTS` 422, `CALL_GROUP_TOO_LARGE` 422, and 409 for `CALL_IN_PROGRESS`,
`ALREADY_IN_CALL`, `CALL_ANSWERED_ELSEWHERE`, `CALL_ALREADY_ACCEPTED`, `CALL_ENDED`, `CALL_NOT_RINGING`,
`CALL_NOT_JOINED`, `CALL_INVALID_ACTION`.

Repeating decline, cancel or leave is harmless (200 with the current call).

History holds calls the user was rung for or took part in, in chats they are still a member of.

Rate limits: the call routes are outside the shared 60-a-minute `api` limit, so a chat that polls cannot
stop someone answering or hanging up. They have `calls-signal` (120 a minute per user) and, for start,
`calls-start` (10 a minute per user).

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

Ids and states only. No token, no room name, no names. When the call ends there is one final event, not
one per participant.

## 7. Provider and webhook

`CallMediaProvider`: `name()`, `mintJoinToken(room, identity, displayName, ttlSeconds, canPublish)`,
`parseWebhook(body, authorization)`. `LiveKitMediaProvider` and `NullMediaProvider` implement it;
`CallMediaProviderFactory` picks one. Swapping the provider means one new class.

LiveKit needs no SDK on the server. Both directions are HS256 JWTs made with the API key and secret
(`firebase/php-jwt`):

- Join token: `iss` = API key, `sub` = user id, `name`, `exp` = now + 600 s, and a `video` grant with
  `room`, `roomJoin`, `canPublish`, `canPublishData`, `canSubscribe`. No admin grants. The 600 s is the
  time to join; it does not limit the call.
- Rooms are not created by the server. LiveKit opens a room when the first participant joins.

`POST /api/calls/webhook/{provider}` (no session; 404 for any name except the configured provider):

- LiveKit sends a JWT in `Authorization` whose `sha256` claim is the base64 SHA-256 of the body. The
  server checks the signature, expiry, `iss` = our API key and the body hash against the raw bytes.
  Anything else answers `401 WEBHOOK_SIGNATURE_INVALID` and changes nothing.
- `room_finished`: ends the call (section 4).
- `participant_left`: the same as that user calling leave. Ignored while the call still rings (a dropped
  caller connection must not cancel the call) and when it is older than the user's latest join.
- `participant_joined`: confirmation only; the accept already recorded the join.
- Other events and unknown rooms: `200`, nothing changes.
- Every branch checks the current state first, so a repeated or late webhook answers
  `{ok: true, changed: false}`.

In the LiveKit project, set the webhook URL to `https://app.gocha.ai/api/calls/webhook/livekit` with the
same API key.

## 8. Timeouts

- When a call starts, `ExpireCallRing` is queued with a 45 s delay. It carries the call id only and
  decides from the database, so it is safe early, late or twice.
- `gocha:calls-sweep` runs every minute from the scheduler: it ends rings that are past the timeout and
  closes calls open for more than 12 h. It is the safety net for a lost job and the only timeout while
  the queue is `sync` (there the job runs at once, finds the call not due and does nothing). With only
  the sweep a ring can last up to about 105 s. Calls should not be switched on before the queue worker
  runs (the same gate as Reverb and push).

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
- **1B-05:** the client. Read `calls.enabled` from `/api/meta`; send `X-Gocha-Device-Id` on call requests;
  on `409 CALL_IN_PROGRESS` answer the given `callId`; call leave on hang-up (the webhook is only the
  backup).
- **1B-06:** group size cap (config `max_group_participants`), `canPublish: false` tokens for listeners
  if wanted.
- **1B-07:** key exchange for end-to-end media encryption. Nothing here carries keys.
- **Ops:** LiveKit project and keys in Infisical, webhook URL, scheduler and queue worker running.

## 12. Not verified

- No real call, client or device has used this.
- LiveKit: a local `livekit-server` 1.14 accepted a minted join token (`/rtc/validate`) and refused one
  signed with another secret. The webhook signature format follows LiveKit's documented scheme and is
  tested only against tokens made in our tests, not a webhook sent by LiveKit.
- Whether LiveKit sends `participant_left` when a client reconnects fully (network switch) or joins again
  with the same identity. If it does, a 1:1 call would end on reconnect; then `participant_left` needs a
  grace period before it hangs up. To be confirmed in 1B-01 / 1B-05 before calls are switched on.
- MariaDB: the migration, its rollback and the call tests were run on a local MariaDB 10.11, and the
  races in section 4 were run with real parallel processes there (150 rounds each, one winner every
  time). Not run on the production server or its exact version. CI runs SQLite only.
