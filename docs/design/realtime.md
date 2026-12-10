# Realtime and sync protocol (1A-04, 1A-05)

Status: merged into `phase/1a`: server side (1A-04, 1A-05) in PR #57, client (1A-06, 1A-07) in PR #69, server runtime scripts (1A-02) in PR #68. Not live in production until the 1A-02 runtime is applied (section 7).

## 1. Shape

- Transport: Laravel Reverb (`laravel/reverb` ^1.13, supports Laravel 10.47+; lock is 10.50), Pusher protocol.
- The database is the source of truth. The socket is only a fast path: every event can be lost and the
  client still converges through the REST cursors in section 5. Nothing is ever delivered only by socket.
- `BROADCAST_DRIVER`: `null` in tests, `log` or `null` locally, `reverb` in production once 1A-02 is done.
  `log` is forced to `null` in every environment except `local` and `testing`, because the log driver would
  write message text to `laravel.log`. A failed broadcast is reported and swallowed; it never fails the API
  request (tested).
- **Hard gate for 1A-02: `BROADCAST_DRIVER=reverb` is only set once `QUEUE_CONNECTION` is off `sync`.**
  With a sync queue every event is published inside the request that caused it.

## 2. Channel and authorisation

Auth endpoint: `POST /api/broadcasting/auth` (`auth:sanctum`, bearer device token, same as every API call).

There is exactly one kind of channel: `private-user.{userId}`, open to that user only. Any other channel
name is refused.

- There is no shared conversation channel. A shared channel cannot filter per subscriber and cannot drop
  someone who was removed or blocked after subscribing. So every event, including typing and receipts, is
  addressed to users, and the server works out the audience again for each event (`ChatRealtime`).
- Audience = users who can list the conversation right now: participants, or only the owner for a
  broadcast list. This is `Conversation::allowsParticipant()`, the rule `authorizeParticipant` uses.
- Minus `UserBlock::hiddenUserIdsFor(actor)` (a block in either direction), the same rule as the unread
  bump. The exception is `message.deleted` for everyone, which reaches every member so nobody keeps the
  message.
- Message events include the sender (their other devices). Typing and receipts exclude the actor.

## 3. Events

Wire event names (Echo: prefix with a dot). All are queued (`ShouldBroadcast`), dispatched after commit, and
sent on user channels. A rolled-back transaction sends nothing.

| Event | Payload | Sent from |
|---|---|---|
| `message.created` | `{conversationId, sequence, message}` | `Message` created hook (covers text, image, group post, broadcast copies, system DMs) |
| `message.updated` | `{conversationId, sequence, reason: "post", message}` | `GroupPostService::act` |
| `message.deleted` | `{conversationId, messageId, sequence, scope}` | `deleteMessage`. `everyone`: all members. `me`: the actor only |
| `conversation.updated` | `{conversationId, reason}` | reasons: `created`, `participants`, `removed`, `message_deleted`, `read`, `preferences` |
| `typing` | `{conversationId, userId, name, typing, ttlSeconds}` | `POST typing` |
| `receipt` | `{conversationId, kind: "delivered"\|"read", byUserId, upToSequence, at}` | `GET conversations`, `GET messages`, `POST read`, only when rows changed |

- `message` is exactly the REST message object (`MessagePayloadFactory`, the old `toMessagePayload`), built
  for each recipient. Recipients whose payload is identical share one event with many channels, so a text
  in a 200-member group is normally 2 broadcasts (sender, everyone else), not 200.
- A message deleted for everyone is never sent again: `act` refuses it (404) and `message.updated` checks
  `deleted_at` before sending.
- N+1: conversations, participants, senders and blocks are loaded once per batch of messages; building a
  payload per recipient runs no queries. A broadcast-list send gathers all its copies into one batch
  (`ChatRealtime::collect`): 36 queries for 10 recipients and 76 for 50, one insert per recipient plus a
  fixed part, down from 176 for 10.
- Socket payloads never call OpenAI. They use a cached translation if one exists, otherwise the original
  text with `isTranslated: false`; the translated text arrives with the next REST fetch.
- Reason `removed` is reserved for removing a member from a group (not built yet). Removing a recipient
  from a broadcast list sends them nothing: a recipient must never learn that a list exists.
- Reason `preferences` (1A-09): the user changed their own mute, hidden or locked flag. It goes to that
  user's channel only, and only when a flag really changed. The refetched row carries the new flags.
- `conversation.updated` is thin on purpose: the list row is per viewer and costs several queries, so the
  client refetches `GET /conversations/{id}` (403, or reason `removed`, means drop the row). For
  `message.created` the client updates the row itself from the message.
- `receipt`: there are no per-reader receipts. The client marks its own outgoing messages with
  `sequence <= upToSequence` as at least `kind`.

## 4. Per-conversation sequence

- `conversations.message_sequence` is a counter. `messages.sequence` is assigned at insert. Unique index
  `(conversation_id, sequence)`; the column stays nullable (see section 8).
- Assignment (`Message` `creating` hook, `MessageSequencer::next`): `UPDATE conversations SET
  message_sequence = message_sequence + 1 WHERE id = ?`, then read the value back, then insert, all in one
  transaction (`Message::save()` opens one for inserts when the caller has none). On MySQL/MariaDB (InnoDB)
  the `UPDATE` takes the conversation row lock until commit, so concurrent senders in one conversation are
  serialised: values are unique, have no gaps from rollbacks, and **become visible in sequence order**.
  That last property is what makes `after=<sequence>` safe: a reader can never see 8 before 7 is committed.
  SQLite (tests) has one writer.
- Taking the row lock first also avoids a deadlock the old flow could hit on InnoDB (two inserts each
  holding a shared foreign-key lock on the conversation, then both updating it). Lock order is always
  conversation, then messages. No MySQL-only SQL is used.
- Sequences are per conversation, not global, and a viewer sees gaps (blocked senders, hidden or deleted
  messages). The client must not treat a gap as loss; it dedupes by message id and orders by sequence.
- A sequence normally never changes. The one exception is the repair in section 8, which can move a
  message up (never down). The client therefore takes the sequence from the latest copy of a message.
- Edits (post actions, deletes) do not get a new sequence. See reconcile in section 5.

## 5. Sync protocol (REST)

`GET /api/conversations/{id}/messages`

- No query params (shipped app): unchanged shape `{messages: [...]}`, ascending, capped at 200. Each
  message gains an additive `sequence` field. Fix: the cap now keeps the newest 200, not the oldest 200.
- `limit` (1 to 200, default 50), `before=<sequence>`, `after=<sequence>` (not both). Any of them switches
  on cursor mode: `{messages: [...ascending], paging: {direction, limit, hasMore, oldestSequence, newestSequence}}`.
  - `limit` only: newest page. `before`: the page just older than that sequence (scroll back).
  - `after`: the oldest messages newer than that sequence (catch-up); repeat while `hasMore`.
  - `503 SYNC_UNAVAILABLE` (`retryable: true`) only while the sequence columns do not exist yet.

`GET /api/conversations`

- No params: unchanged `{conversations: [...]}`.
- `limit` (1 to 100, default 30) and/or `cursor`: `{conversations, paging: {limit, nextCursor, hasMore}}`.
  Same order as the unpaged list: chats with messages by `last_message_at` descending, then chats with no
  message yet by `updated_at` descending; the id breaks ties. `cursor` is opaque.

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
- Subscribe to `private-user.{id}` only. Events for every conversation arrive there; the client routes
  them by `conversationId` and ignores typing and receipts for chats that are not open.
- Reconnect with backoff and jitter; a 401/403 from channel auth or a socket error never signs the user
  out (session stability rule). Only `/api/me` 401/419 does.
- Message store keyed by id, ordered by `sequence`; optimistic sends carry a client id and are replaced by
  the `201` response or the `message.created` echo, whichever comes first.
- Typing can keep using `POST typing`; the `GET typing` poll is dropped while the socket is up.

As built:

- **Switch.** The client reads the socket address from `GET /api/meta` (`realtime: {key, host, port,
  scheme, path}` or `null`). The server publishes it only when `BROADCAST_DRIVER=reverb`, `REVERB_APP_KEY`
  and `REVERB_CLIENT_HOST` are set. The other keys are `REVERB_CLIENT_PORT` (443), `REVERB_CLIENT_SCHEME`
  (`https`) and `REVERB_CLIENT_PATH` (`/ws` in production). With `null` the app opens no socket and polls
  as before. Native builds have no build-time env, which is why the address comes from the API.
- **Library.** pusher-js 8: the web build on web, the `pusher-js/worker` build on native (the
  `react-native` build needs the NetInfo native module). Code: `src/realtime/`.
- **Origin.** React Native adds the header itself. Android `WebSocketModule` and iOS SocketRocket both
  send `Origin: https://app.gocha.ai` for `wss://app.gocha.ai/...`, so `REVERB_ALLOWED_ORIGINS=app.gocha.ai`
  covers web and native. Read from the React Native 0.87 sources; not yet seen on a device.
- **Catch-up.** One request per chat in the normal case: the newest page. `after=` pages follow only when
  that page does not reach the highest sequence the chat holds. The API allows 60 requests a minute per
  user, so the client does not walk `after=` for every chat on every reconnect.
- **Own echo.** The server does not echo a client id, so while a send is unanswered the client holds its
  own `message.created` events and matches them against the `201`.
- **Delivered.** A message delivered by socket is never fetched, so the client calls
  `GET /conversations?limit=1` (at most every 4 s) to mark it delivered. A dedicated acknowledge endpoint
  would be cheaper; see 1A-08.
- **Polling while live.** Messages every 45 s (newest 50), the list every 60 s, no typing poll. Without a
  live socket every message poll rereads the newest 200, as before realtime.
- **Request budget.** Mark-read at most every 5 s per chat, one catch-up per 10 s, one list fetch at a
  time. The reconnect backoff is reset only after a connection has stayed live for 30 s, so a server
  that accepts and drops is retried ever more slowly.
- **Empty cursor page.** For a chat with history on screen the client reads the plain list once instead
  of trusting it (the sequence backfill window).

## 7. Server runtime (1A-02)

Scripts and runbook: `scripts/server/` and `docs/ops/server-runtime.md`. Not applied to the server yet.

Rydit already runs Reverb on this VPS. Gocha's instance must be separate:

| Item | Gocha value | Why |
|---|---|---|
| Listen | `REVERB_SERVER_HOST=127.0.0.1`, `REVERB_SERVER_PORT=8091` | Reverb's default 8080 is the likely Rydit port. Confirm 8091 is free with `ss -ltnp` |
| App id / key / secret | `REVERB_APP_ID=gocha-prod` (`gocha-staging`), key and secret generated, stored in Infisical | never reuse Rydit's |
| Supervisor programs | `gocha-reverb`, `gocha-queue` (`gocha-staging-*`) | Rydit's program names stay untouched |
| Public path | `wss://app.gocha.ai/ws/app/{key}`; nginx strips `/ws` and proxies to `127.0.0.1:8091` | `/app` is already an SPA route on this host. `/apps/*` (publish API) is not exposed |
| Laravel to Reverb | `REVERB_HOST=127.0.0.1`, `REVERB_PORT=8091`, `REVERB_SCHEME=http` | publish stays on loopback |
| Allowed origins | `REVERB_ALLOWED_ORIGINS=app.gocha.ai` (the production default) | Reverb compares the **host** of the `Origin` header, so list hosts, not URLs. A socket with no `Origin` is refused: confirm the native apps send one (1A-06) |
| Redis / cache | own `REDIS_PREFIX` and `CACHE_PREFIX` (and Redis DB) | `reverb:restart` signals through the cache; a shared prefix would restart Rydit's server |

Order of work for 1A-02, and the gate:

1. Queue worker running and `QUEUE_CONNECTION` off `sync`.
2. Reverb running, nginx upgrade headers and a long `proxy_read_timeout`, `reverb:restart` and
   `queue:restart` in the deploy script, websocket and queue health in the smoke checks.
3. Only then `BROADCAST_DRIVER=reverb`. Never before step 1.
4. Last, `REVERB_CLIENT_HOST=app.gocha.ai`, `REVERB_CLIENT_PORT=443`, `REVERB_CLIENT_SCHEME=https`,
   `REVERB_CLIENT_PATH=/ws`. This is what turns the sockets on in the apps; removing
   `REVERB_CLIENT_HOST` turns them off again without a release.

## 8. Migration, deploy and rollback

`2026_12_10_000001_add_message_sequences`:

1. adds the two columns;
2. in one statement moves every conversation's counter past its existing messages, so a message sent
   while the backfill runs takes a number after the old history;
3. numbers the old rows 1..n in `id` order, one conversation at a time under the row lock;
4. adds the unique index.

It is idempotent (safe to re-run after a partial failure). Rehearse on staging with a copy of production.

Deploy window. When `php artisan migrate:status` shows a pending migration, `scripts/deploy-to-contabo.sh`
puts the API in maintenance mode around `migrate` (503 with `Retry-After` for a few seconds; the static
web shell stays up) and always brings it back. A deploy with nothing to migrate has no 503 window, and a
maintenance mode that was already on before the deploy is left on. Independently,
the code works without the columns: sends are stored with no sequence, chat lists, message lists and
read receipts behave as before, and only cursor requests answer 503. The migration then numbers those
messages too.

Rollback to the previous code. The older code runs fine against the new schema and inserts messages with
no sequence. Those rows are invisible to cursor sync until numbered. After rolling forward again, run:

```bash
php artisan gocha:messages-resequence --dry-run   # report only
php artisan gocha:messages-resequence             # number them; safe to repeat
```

It renumbers from the first unnumbered message onwards in `id` order, so a message sent before the repair
ran still ends up after the older ones. Earlier messages keep their sequence. `--conversation=<id>` limits
it to one chat.

After a repair, messages that already had a number can have moved up. A client that only asks for
`after=<highest sequence held>` would miss a newly numbered message that landed below its cursor, and
would keep the old number on its cached copy of a moved one. So the 1A-06 client must not rely on `after=` cursors alone:
it reconciles the newest page (section 5, step 4) on every catch-up and takes each message's sequence from
that response.
