# Realtime and sync protocol (1A-04, 1A-05)

Status: server side built in `feature/1a-04-realtime-server`. Server runtime is 1A-02, client is 1A-06.

## 1. Shape

- Transport: Laravel Reverb (`laravel/reverb` ^1.13, supports Laravel 10.47+; lock is 10.50), Pusher protocol.
- The database is the source of truth. The socket is only a fast path: every event can be lost and the
  client still converges through the REST cursors in section 5. Nothing is ever delivered only by socket.
- `BROADCAST_DRIVER`: `null` in tests, `log` or `null` locally, `reverb` in production once 1A-02 is done.
  `log` is forced to `null` when `APP_ENV=production`, because the log driver would write message text to
  `laravel.log`. A failed broadcast is reported and swallowed; it never fails the API request.

## 2. Channels and authorisation

Auth endpoint: `POST /api/broadcasting/auth` (`auth:sanctum`, bearer device token, same as every API call).

| Channel (wire name) | Who may subscribe | Carries |
|---|---|---|
| `private-user.{userId}` | that user only | message and conversation-list events, shaped for that user |
| `private-conversation.{conversationId}` | `Conversation::allowsParticipant()`; denied for a DM with a block in either direction | typing, receipts |

- `allowsParticipant()` is the single rule now shared by `authorizeParticipant` and `routes/channels.php`:
  a participant row exists, and for a broadcast list only the owner.
- Message content never goes on the conversation channel. A shared channel cannot filter per subscriber,
  and the message payload is per viewer (`isOutgoing`, translation, `post.canClaim` and so on). So message
  events fan out to user channels and the server decides who gets them.
- Recipients of a message event = users who can list the conversation (participants; owner only for a
  broadcast list) minus `UserBlock::hiddenUserIdsFor(sender)`. This is the same rule as the unread bump.
  The sender is included so their other devices update.
- Known limit: a typing event in a group reaches a subscriber who blocked the typist (same as today's
  `GET typing`). The client drops typing from users in its block list. Typing in a blocked DM is not sent.

## 3. Events

Wire event names (Echo: prefix with a dot). All are queued (`ShouldBroadcast`) and dispatched after commit.

| Event | Channel | Payload | Sent from |
|---|---|---|---|
| `message.created` | user | `{conversationId, sequence, message}` | `Message` created hook (covers text, image, group post, broadcast copies, system DMs) |
| `message.updated` | user | `{conversationId, sequence, reason: "post", message}` | `GroupPostService::act` |
| `message.deleted` | user | `{conversationId, messageId, sequence, scope}` | `deleteMessage`. `everyone`: all listing users. `me`: the actor only |
| `conversation.updated` | user | `{conversationId, reason}` | reasons: `created`, `participants`, `message_deleted`, `read` |
| `typing` | conversation | `{conversationId, userId, name, typing, ttlSeconds}` | `POST typing` |
| `receipt` | conversation | `{conversationId, kind: "delivered"\|"read", byUserId, upToSequence, at}` | `GET conversations`, `GET messages`, `POST read`, only when rows changed |

- `message` is exactly the REST message object (`MessagePayloadFactory`, the old `toMessagePayload`), built
  for each recipient. Recipients whose payload is identical share one event with many channels, so a text
  in a 200-member group is normally 2 broadcasts (sender, everyone else), not 200.
- N+1: sender and `responses.user` are loaded once per message; building per recipient runs no queries.
  Audience costs 2 queries (conversation, participants) and 2 for blocks, per message.
- Socket payloads never call OpenAI. They use a cached translation if one exists, otherwise the original
  text with `isTranslated: false`; the translated text arrives with the next REST fetch.
- `conversation.updated` is thin on purpose: the list row is per viewer and costs several queries, so the
  client refetches `GET /conversations/{id}` (403 means it was removed). For `message.created` the client
  updates the row itself from the message (preview, `lastActivityAt`, unread +1 when incoming and not open).
- `receipt`: there are no per-reader receipts. The client marks its own outgoing messages with
  `sequence <= upToSequence` as at least `kind`.

## 4. Per-conversation sequence

- `conversations.message_sequence` is a counter. `messages.sequence` is assigned once at insert and never
  changes. Unique index `(conversation_id, sequence)`; the column stays nullable (see migration notes).
- Assignment (`Message` `creating` hook): `UPDATE conversations SET message_sequence = message_sequence + 1
  WHERE id = ?`, then read the value back, then insert, all in one transaction (`Message::save()` opens one
  for inserts when the caller has none). On MySQL/MariaDB (InnoDB) the `UPDATE` takes the conversation row
  lock until commit, so concurrent senders in one conversation are serialised: values are unique, have no
  gaps from rollbacks, and **become visible in sequence order**. That last property is what makes
  `after=<sequence>` safe: a reader can never see 8 before 7 is committed. SQLite (tests) has one writer.
- Taking the row lock first also avoids a deadlock the old flow could hit on InnoDB (two inserts each
  holding a shared foreign-key lock on the conversation, then both updating it). Lock order is always conversation, then
  messages. No MySQL-only SQL is used.
- Sequences are per conversation, not global, and a viewer sees gaps (blocked senders, hidden or deleted
  messages). The client must not treat a gap as loss; it dedupes by message id and orders by sequence.
- Edits (post actions, deletes) do not get a new sequence. See reconcile in section 5.

## 5. Sync protocol (REST)

`GET /api/conversations/{id}/messages`

- No query params (shipped app): unchanged shape `{messages: [...]}`, ascending, capped at 200. Each
  message gains an additive `sequence` field. Fix: the cap now keeps the newest 200, not the oldest 200.
- `limit` (1 to 200, default 50), `before=<sequence>`, `after=<sequence>` (not both). Any of them switches
  on cursor mode: `{messages: [...ascending], paging: {direction, limit, hasMore, oldestSequence, newestSequence}}`.
  - `limit` only: newest page. `before`: the page just older than that sequence (scroll back).
  - `after`: the oldest messages newer than that sequence (catch-up); repeat while `hasMore`.

`GET /api/conversations`

- No params: unchanged `{conversations: [...]}`.
- `limit` (1 to 100, default 30) and/or `cursor`: `{conversations, paging: {nextCursor, hasMore}}`, ordered
  by last activity (`last_message_at`, else `updated_at`) then id, both descending. `cursor` is opaque.

Catch-up contract (connect, reconnect, app resume, account switch):

1. Subscribe first, buffer events, then fetch, then apply the buffer (dedupe by id). This closes the gap
   between fetch and subscribe.
2. Conversation list: refetch from the first page until a row older than the last successful sync.
3. Open or cached conversation: `after=<highest sequence held>` until `hasMore` is false.
4. Reconcile edits: refetch the newest page (`limit` only). Inside `[oldestSequence, newestSequence]` the
   response is authoritative: replace matching messages, drop local ones that are missing (deleted, hidden
   or blocked). Older cached pages are reconciled when scrolled to.

Polling fallback: REST polling stays. While the socket is `connected` the client polls slowly (30 to 60 s)
as a safety net; when it is not, it returns to today's 2 s / 4 s / 8 s loops, now using `after`. Polling
is only removed after the socket path is proven (1A-06).

## 6. Client (1A-06)

- One socket per active account, authenticated with that account's token. Switching account closes the
  socket and opens a new one; inactive accounts get push (1A-08), not a socket.
- Subscribe to `private-user.{id}` always and `private-conversation.{id}` only while that chat is open.
- Reconnect with backoff and jitter; a 401/403 from channel auth or a socket error never signs the user
  out (session stability rule). Only `/api/me` 401/419 does.
- Message store keyed by id, ordered by `sequence`; optimistic sends carry a client id and are replaced by
  the `201` response or the `message.created` echo, whichever comes first.
- Typing can keep using `POST typing`; the `GET typing` poll is dropped while the socket is up.

## 7. Server runtime (1A-02, not done here)

Rydit already runs Reverb on this VPS. Gocha's instance must be separate:

| Item | Gocha value | Why |
|---|---|---|
| Listen | `REVERB_SERVER_HOST=127.0.0.1`, `REVERB_SERVER_PORT=8091` | Reverb's default 8080 is the likely Rydit port. Confirm 8091 is free with `ss -ltnp` |
| App id / key / secret | `REVERB_APP_ID=gocha-prod` (`gocha-staging`), key and secret generated, stored in Infisical | never reuse Rydit's |
| Supervisor programs | `gocha-reverb`, `gocha-queue` (`gocha-staging-*`) | Rydit's program names stay untouched |
| Public path | `wss://app.gocha.ai/ws/app/{key}`; nginx strips `/ws` and proxies to `127.0.0.1:8091` | `/app` is already an SPA route on this host. `/apps/*` (publish API) is not exposed |
| Laravel to Reverb | `REVERB_HOST=127.0.0.1`, `REVERB_PORT=8091`, `REVERB_SCHEME=http` | publish stays on loopback |
| Redis / cache | own `REDIS_PREFIX` and `CACHE_PREFIX` (and Redis DB) | `reverb:restart` signals through the cache; a shared prefix would restart Rydit's server |

Also for 1A-02: a queue worker (events are queued; with `QUEUE_CONNECTION=sync` they publish inside the
request), `reverb:restart` and `queue:restart` in the deploy script, nginx websocket upgrade headers and
a long `proxy_read_timeout`, websocket and queue health in the smoke checks.

## 8. Migration notes

`2026_12_10_000001_add_message_sequences` adds the two columns, backfills each conversation in `id` order
under a row lock, then adds the unique index. It is idempotent (safe to re-run after a partial failure) and
never renumbers a message that already has a sequence. Rehearse on staging with a copy of production.
Run it in maintenance mode or straight after the code lands: between the new code going live and the
columns existing, sending a message fails.
