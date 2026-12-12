# AI pipeline (4-01)

Event-driven AI work: a new message queues one small job for its conversation, and every paid
model call passes one gate (consent, circuit breaker, budgets) and is written to a ledger.
Built **off**: `GOCHA_AI_PIPELINE_ENABLED=false`. With the flag off nothing here runs and
Catch Up works exactly as shipped (the 5-minute `gocha:catch-up-generate` sweep, hourly call
budget of `MeteredOpenAiClient`).

Code: `app/Services/Ai/Pipeline/`, `app/Services/Ai/AiCircuitBreaker.php`,
`app/Jobs/Ai/ProcessConversationAi.php`, config `gocha.ai_pipeline`, admin page `/admin/ai`.

```
Message::created
  -> ChatRealtime::sendCreated (after commit, after the broadcast)
  -> AiPipeline::messagesCreated     filter types, sender consent and conversation types, debounce, backpressure
  -> ProcessConversationAi (queue `ai`, delayed)
  -> AiPipeline::process             one run per conversation, consumers by priority
  -> consumer (today: CatchUpConsumer)
  -> AiGate::run                     kill switch -> consent -> breaker -> budgets -> tier
  -> MeteredOpenAiClient::chatJsonFor(reservation)   breaker again, one HTTP attempt
  -> AiBudget::settle                ledger row corrected to the real cost
```

## 1. Events and triggers

One event: a message was created and committed. The hook is in `ChatRealtime::sendCreated`,
after push and after the realtime broadcast (in a `finally`, so it runs even when the broadcast
failed), so every code path that creates a message is covered (including batches from
`collect()`) and the hook can never delay the broadcast.

| Starts work | Does not |
|---|---|
| `text`, `image`, `voice`, `file`, `offer`, `poll`, `rsvp`, `ride` | `emoji`, `call`, `order`, `reservation` |

A message also starts nothing when it is deleted or its **sender has not agreed to AI**: such a
message can never be put in a prompt, so it changes nothing a model may read. Nor does a message
in a conversation type no consumer handles (`gocha.ai_pipeline.consumer_types`; Catch Up handles
`dm` and `group`, not the broadcast list itself, whose copies land in direct chats). The list is
`gocha.ai_pipeline.trigger_types`. Edits, reactions, read receipts and deletions are not events;
a consumer that needs them later (4-05 voice transcripts arriving) calls `AiPipeline::arm()`.

## 2. Queue and workers

- Queue **`ai`**, on the existing Redis connection, served by its own supervisor program
  **`gocha-ai`**, **one process** (`GOCHA_AI_PROCS`, default 1), `--tries=1 --timeout=85`.
  `scripts/server/provision-runtime.sh` creates it with the other programs (not run yet).
- It is not the `default` queue (push, broadcasts: `gocha-queue`, 2 processes) and not
  `website-reader` / `business-extraction` (`gocha-website-reader`, 1 process). A slow model
  can therefore only delay other AI work.
- One process on purpose: the VPS is shared with Rydit, and an AI job mostly waits on OpenAI,
  so more processes buy throughput at the cost of RAM (about 60 to 80 MB each) and of faster
  spending. Go to 2 only when the admin page shows the queue staying above the soft depth
  while the budgets still have room. Never more than 2 on this server.
- The job carries the conversation id only. Chat text is read from the database when it runs
  and never reaches Redis or `failed_jobs`.

## 3. Debounce and batching

One pending job per conversation per window. The first message takes a cache key
(`Cache::add('ai:pipeline:pending:{id}')`, one cache write per conversation, TTL busy window +
5 minutes) and queues the job with a delay; messages that arrive meanwhile find the key and do
nothing. If queueing the job fails the key is dropped again, so the next message retries. When the job starts it clears the key first, so
anything that arrives while it runs opens the next window. The window is fixed from the first
message (not sliding), so the wait has an upper bound.

| Conversation | Window |
|---|---|
| Direct (1:1) | 20 s |
| Group, broadcast | 60 s |
| Busy: 30 or more messages in 5 minutes | 180 s |

"Busy" is counted from the `messages` table (index `conversation_id, created_at`), in one
grouped query for every conversation that opens a window in the same send.

Batching follows from this: one job handles everything that arrived in the window, and the
consumer reads the conversation's recent messages once (Catch Up: the last 20).

Per job: at most 12 paid calls (failed attempts count) and no new call after 50 s (the job
timeout is 85 s, the queue's `retry_after` 90 s). What is left is handed to a follow-up job
through the same debounce, **but only when the run made progress** (wrote at least one brief)
or put work off on purpose (below). A run where every attempt failed queues nothing: the same
failures would repeat every minute and drain the budgets. The next message or the sweep picks
the work up. Catch Up through the pipeline also leaves a brief alone that is younger than 120 s
and comes back for it later (a deliberate deferral, which does queue a follow-up), so a lively
chat costs one brief per person per two minutes at most.

**Failure cooldown.** With the flag on, a brief that failed (the validator rejected the answer,
a 4xx such as a wrong model name or a missing key, a timeout) is remembered in the cache as
`ai:catch_up:failed:{user}:{conversation}` = the latest message id, for
`catch_up.failure_cooldown_seconds` (900). Until a newer message arrives or the cooldown ends,
the pipeline and the sweep skip that brief without a call. Refusals (budget, breaker, consent)
are not failures and are not remembered.

The key is a dedupe, not a lock. On the `file` cache store two requests in the same
millisecond can both pass; the second job then finds nothing to do. Money never depends on it.
If a job is lost the key runs out (window + 5 minutes) and the next message queues again.

## 4. The gate: one choke point (and where 4-02 plugs in)

`AiGate::run($feature, $user, $call, $conversationId, $correlationId, $promptBytes)` is the only
way a pipeline feature reaches a model. The tiered client method
`MeteredOpenAiClient::chatJsonFor()` needs the `AiReservation` that only the gate hands out:
its constructor and factory are private and only `AiBudget::reserve()` makes one (through a
closure bound to the class), and it cannot be cloned or unserialized. `$promptBytes` is
`AiGate::promptBytes($messages)` of the prompt the call sends; the client refuses a bigger one
before sending. In order:

1. **Kill switch** and known feature.
2. **Consent**: `AiConsent::canTrigger($user, $feature)` for the person the work is for (switch on and the consent version the feature needs).
3. **Breaker**: refuse while it is open (section 7).
4. **Budgets**: take the estimate from the counters (section 5). Refusals name the budget.
5. **Tier**: the feature's tier, or the cheap one in saver mode (section 6).
6. The call. Then the ledger row is corrected: real cost when it answered (also when the
   answer was unusable: it was billed); the estimate kept when it failed in a way that may
   have been billed (timeout, 408, 429, 5xx); everything given back (`released`) when nothing
   was sent (`OpenAiNotSentException`: no key, base URL not allowed, prompt over its
   reservation; the breaker refusing inside the client) or OpenAI refused the request before
   doing any work (any other 4xx, including 401/403/404).

**Embeddings (4-03)** pass the same gate: `AiGate::runEmbedding(...)` does steps 1 to 4 and 6
unchanged, and in step 5 takes the embedding model (`gocha.ai_retrieval.embedding_model`,
ledger tier `embedding`) instead of a chat tier; saver mode changes nothing for it.
`MeteredOpenAiClient::embeddingsFor()` accepts only such a reservation and `chatJsonFor()`
refuses one, so neither can be paid for with the other's estimate. The estimate is the inputs'
UTF-8 bytes (`AiGate::inputBytes`) at the model's price; the client refuses a bigger input.

A refusal is `AiRefusedException` with a reason code: `disabled`, `consent`, `breaker_open`,
`global_month`, `global_day`, `feature_day`, `user_day`. `consent` and `user_day` concern one
person, so loops over people continue; the others stop the loop.

**Consent lives in `AiConsent`** (4-02, `docs/design/ai-consent.md`): `canTrigger(user,
feature)`, `canProcessContentOf(sender, feature)`, `canShowOutputTo(viewer, feature)`,
`filterMessages(messages, feature)`. The pipeline asks it in two places: the hook
(`messageMayStartWork`: did this sender agree to any scope?) and the gate (`canTrigger` for the
feature). `CatchUpBriefGenerator` asks it too, with the flag on and off: `canTrigger($reader)`,
`filterMessages()` for the senders, and `stillAllowsContentOf()` (the reader and every sender in
the prompt, rows locked) again before a brief is stored. Each
feature needs a consent version (`gocha.ai.consent.feature_versions`): `catch_up` and
`assistant_chat` need 1, `retrieval_index`, `attention` and `suggested_replies` need 2 (the
always-on wording), so a consumer of those must pass its own feature name to
`filterMessages`. On withdrawal `PurgeAiDerivedData` runs the purgers in
`gocha.ai.consent.purgers` with the withdrawal time (`purge(userId, before)`: only data made up
to it); a consumer that stores derived data adds one. Until a purge succeeds
`users.ai_purge_pending_at` stays set and `gocha:ai-consent-purge-retry` runs it again every 5
minutes. The ledger holds no content and is kept.

## 5. Budgets

Money is in integer **micro-dollars** (1 000 000 = 1 USD). Days and months are UTC.

| Budget | Config (`gocha.ai_pipeline`) | Start value | At the limit |
|---|---|---|---|
| Per person, per day | `budgets.user_daily_micros` | 50 000 ($0.05) | That person's AI work stops until midnight UTC. Others are not affected. Log only. |
| Per feature, per day | `features.<name>.daily_micros` | catch_up 3 000 000 ($3) | That feature stops. Email once. |
| Global, per day | `budgets.global_daily_micros` | 5 000 000 ($5) | Each feature stops at its ceiling (below). Email at 80% and at the stop. |
| Global, per month | `budgets.global_monthly_micros` | 100 000 000 ($100) | Same ceilings, until the month ends. Email once. |

**These numbers are start values and not approved.** They must come from one week of measured
traffic (Phase 4 release gate) and the client's approval. Every one has an env override
(`GOCHA_AI_BUDGET_*`, listed in `.env.example`).

**Degrade order.** Each feature has a priority and a ceiling: the share of the global daily and
monthly budgets it may spend into. As the day's spend rises, work drops out lowest first:

| Global spend | What happens |
|---|---|
| from 80% | Saver mode: every call uses the cheap tier. `suggested_replies` (low, ceiling 80) stops. |
| from 90% | `attention`, `retrieval_index` and `catch_up_overview` (normal, ceiling 90) stop. |
| from 95% | `catch_up` (high, ceiling 95) stops. The sweep stops with it. |
| 100% | `assistant_chat` (interactive, ceiling 100) stops. Nothing is spent until the period ends. |

`suggested_replies` (4-07) is paid on request, never by a job (section 17). `catch_up` has a consumer, `catch_up_overview` (4-05: the overall Catch Up summary, own daily
budget `GOCHA_AI_BUDGET_CATCH_UP_OVERVIEW_DAILY_MICROS`, start value $0.50, 250 output tokens) is
paid by the sweep (below), and `retrieval_index` has one while `GOCHA_AI_RETRIEVAL_ENABLED` is on
(4-03); the other names are reserved with their settings so the order is fixed before 4-05 to
4-08 add them. What the user sees at a limit is the feature's
existing "nothing new" state (Catch Up keeps showing the last briefs).

**How a spend works** (`AiBudget`). Table `ai_budget_counters` has one row per budget and
period (`global`, `feature:<name>`, `user:<id>`). A call takes its estimate from up to four
rows in one transaction, always in the order global month, global day, feature day, user day,
each with one conditional statement. The day and the month come from one reading of the clock,
so they always agree at a month boundary.

**The estimate is the call's worst case**: the larger of `features.<name>.estimate_micros` and
the price, at the chosen model's price, of the whole prompt (its UTF-8 bytes as sent, an upper
bound on its tokens, plus 64 tokens of framing) and of every output token it may produce
(`max_output_tokens`, which the client never exceeds). A Catch Up prompt of 20 messages of 4000
characters reserves about 12 400 micro-dollars on `gpt-4o-mini` instead of 800. The real cost
is usually much lower and the difference goes back when the call is settled.

```sql
UPDATE ai_budget_counters SET spent_micros = spent_micros + :cost, calls = calls + 1
WHERE scope = :scope AND period = :period AND spent_micros + :cost <= :limit
```

The first spender holds the row lock; the next one waits, then sees the new total. If any row
refuses, the transaction rolls back and nothing is spent anywhere. Afterwards the estimate is
corrected to the real cost in the same row order, so reserve and settle cannot deadlock.
Because the client refuses a prompt larger than the one reserved for and caps the output, a
settled call cannot cost more than its estimate, so **the limits are hard** as long as the
price table matches the provider's prices. (If one ever did cost more, the overshoot is still
charged in full and the next reserve sees it.) `AiBudgetConcurrencyTest` proves the limits
with parallel processes on MariaDB.

**Reservations nobody settled.** A job that dies between reserve and settle (killed, out of
memory, a deploy) leaves its row `reserved` and its estimate on the counters.
`gocha:ai-reservations-expire` (every 5 minutes, also with the flag off, a no-op when nothing is
reserved) closes rows still `reserved` after `stale_reservation_minutes` (15; a call takes well
under a minute): status `failed`, cost 0, and the estimate is taken off the counters of the day
and month it was charged to (calls stay counted, one may have been sent). Each row is claimed
with the same conditional update as settle, so a late settle and the cleanup never both apply
and a second run changes nothing (log `gocha.ai_pipeline.reservations_expired`). The cost of a
call that was in fact sent before the worker died is lost to the counters; it is bounded by
one estimate per dead worker and the provider's invoice stays the final word.

**Ledger.** `ai_usage_ledger`: one row per paid call with feature, user id, conversation id,
tier, model, tokens, cost, latency, status (`reserved`, `settled`, `failed`, `released`) and
the correlation id. No text. Cost = tokens x the price table `gocha.ai_pipeline.prices`
(micro-dollars per 1000 tokens, rounded up); a model without a price, or with a price that is
not two whole numbers of zero or more (a negative or misspelt entry), is charged at the
deliberately high `default_price` (and a bad `default_price` at 5000 / 15000), so a typo can
make a call look dearer, never cheaper or negative. **The price table must be checked against the provider's
price page before the flag is turned on**; the provider's invoice stays the final word.

The older hourly call budgets (`gocha.openai.hourly_budget` and the transcription and
business-extraction ones) are unchanged. They still guard the calls that do not go through
the gate yet: Gocha AI chat (its 4-08 Find it path is gated, section 16), translation,
transcription, business drafts. Moving those behind the gate is a small step per feature and is
left for 4-11.

## 6. Model tiers

`gocha.ai_pipeline.tiers`: `cheap` (`GOCHA_AI_MODEL_CHEAP`, default the Catch Up model,
`gpt-4o-mini`), `standard` (`GOCHA_AI_MODEL_STANDARD`), `premium` (`GOCHA_AI_MODEL_PREMIUM`).
Each feature names its tier in config; **every feature starts on `cheap`**. The gate picks the
model, never the consumer, and drops to `cheap` in saver mode. A feature moves up a tier only
with an evaluation set that shows the cheap model failing (Phase 4 quality gate).

## 7. Circuit breaker

`AiCircuitBreaker`, asked and told by `MeteredOpenAiClient::postWithRetry`, so it covers every
OpenAI call of the app (chat, transcription, business drafts) **while the flag is on**. With
the flag off it is inert.

- **Closed.** Calls pass. Finished calls are counted per minute.
- **Opens** when, in the last 5 minutes, at least 10 calls finished and 50% failed (HTTP 401,
  403, 408, 429, 5xx, timeouts) or 60% were slow (a chat call over 12 s); or **at once only
  when OpenAI answers 401 with the error code `invalid_api_key`** (the code is read from the
  error body; the message, which echoes part of the key, is never logged or kept). Other
  401/403 answers (a project without access to a model, a region refusal) concern one request
  and count as ordinary failures. A 400/404/422 is our own mistake and does not count.
- **Open.** Every call is refused before any budget is taken or request sent, for 120 s.
- **Half-open.** After the pause one probe call is let through. Good: closed, and the old
  failures no longer count. Bad or slow: open again for twice as long, up to 15 min. The probe
  slot is held at least as long as the slowest OpenAI call of the app can take (chat: 3 tries
  of timeout + connect timeout, transcription, business drafts; read from config, at least
  `probe_seconds`), so a second probe cannot start while the first is still waiting, and it
  is released in a `finally` when the call ends, so a probe whose answer decided nothing (a
  400) lets the next caller probe at once.
- An admin can close it by hand on `/admin/ai` (password re-check, audited).

State is in the cache. It is a safety heuristic: a lost or raced update costs a few calls,
never money past a budget. The older `openai:circuit` flag (hourly call budget spent) still
exists, is honoured by the tiered call, and is shown on the admin page.

## 8. Backpressure

Depth = jobs **ready to run** on `ai`: on Redis the length of the ready list (`LLEN
queues:ai`), not the delayed jobs (each pending conversation's job waits out its debounce
window there) and not the running ones; other drivers report their total size. Read once per
send that opens a window and once when a job starts, never per message.

| Depth | Effect |
|---|---|
| below 200 (`GOCHA_AI_QUEUE_SOFT_DEPTH`) | Everything runs. |
| from 200 | Jobs run only consumers with priority `high` or above. Lower ones are dropped, not postponed. |
| from 1000 (`GOCHA_AI_QUEUE_HARD_DEPTH`) | Nothing is queued; the conversation is not asked again for a minute. The sweep catches up. |

With one worker a job takes up to 50 s, so 200 ready jobs is already more than an hour behind.
Tune the numbers after the staging week. While the hard depth is reached a cache flag
(`ai:pipeline:shed`, 60 s) makes every send skip the hook with one cache read.

## 9. Alerts and the admin page

Log codes (ids, counts and reason codes only; never text, prompts or keys):

| Code | When |
|---|---|
| `gocha.ai_pipeline.call` | A paid call was settled: feature, tier, model, user id, cost. |
| `gocha.ai_pipeline.refused` | The gate said no: reason, feature, user id. |
| `gocha.ai_pipeline.budget_reached` | A budget refused: which one, period. |
| `gocha.ai_pipeline.budget_warning` | Global daily spend passed 80%. |
| `gocha.ai_pipeline.breaker_opened` / `_half_open` / `_closed` | Breaker transitions, with the reason. |
| `gocha.ai_pipeline.shed` | Backpressure dropped work: `queue_soft` or `queue_hard`, depth. |
| `gocha.ai_pipeline.skipped_sync_queue` | Flag on but the queue is `sync` (once an hour). |
| `gocha.ai_pipeline.reservations_expired` | The cleanup closed reservations nobody settled: count. |

Emails through `SuperAdminAlerter` (deduplicated, no content): breaker opened, global daily
budget at 80%, global or feature budget reached. A person reaching their own daily budget is
normal and is only logged.

**`/admin/ai`** (permission `ai.view`, role `admin` only; support is refused): pipeline state,
breaker state with the last 5 minutes, queue depth, every budget with spent / left / refused,
usage and cost by day and feature for 14 days, the ten highest spenders today (user ids), the
tier models. Read-only. One action, `POST /admin/ai/breaker/reset` (`ai.manage`): asks for the
admin's own password again (the 3-17 step-up, `throttle:admin-reauth`) and writes
`ai.breaker_reset` to the audit log; a wrong password writes `ai.breaker_reset_refused`.

## 10. How the next tasks use it

A feature is: a name in `AiFeature` and `gocha.ai_pipeline.features` (priority, tier, ceiling,
daily budget, estimate), and, if it reacts to messages, a class implementing
`AiPipelineConsumer` registered in `gocha.ai_pipeline.consumers`. Its rules: every model call
through `AiGate::run`; ask `$run->canCall()` before each call; safe to run twice.

| Task | How it plugs in |
|---|---|
| 4-02 consent | Done: `docs/design/ai-consent.md`. Versions per feature, re-ask, withdrawal purgers. |
| 4-03 retrieval | Done, off (`GOCHA_AI_RETRIEVAL_ENABLED`): `docs/design/ai-retrieval.md`. Consumer `retrieval_index` (listed only while its flag is on; `dm` and `group`) embeds consented messages (`filterMessages(…, RETRIEVAL_INDEX)`, consent version 2) through `AiGate::runEmbedding` and `MeteredOpenAiClient::embeddingsFor`; purger `RetrievalEmbeddingPurger`. A search question is embedded as `assistant_chat`, from the request, through the same gate. |
| 4-05 Catch Up upgrade | Done. Same consumer and generator; the brief now carries `items` (needs attention / follow up, each citing a message ref of its `BuiltPrompt`, checked by the shared 4-04 `OutputValidator`) and voice-note transcripts. A transcript that arrives re-arms the conversation (`ChatRealtime`, reason `transcript`) and makes the brief stale. The overall summary is `CatchUpOverviewGenerator`, feature `catch_up_overview`, run by the sweep after the briefs (section 12). |
| 4-06 attention | Done, off (`GOCHA_ATTENTION_ENABLED`): section 15. No consumer and no call of its own: the Catch Up brief call also names each item's signal. The `attention` feature row stays reserved (its budget is unused); its consent version (2) is what detection asks for. |
| 4-07 suggested replies | Done, off (`GOCHA_SUGGESTED_REPLIES_ENABLED`): section 17. Not a consumer: made on request (the reader's app asks when the chat is opened), one call through `AiGate` as feature `suggested_replies` (priority low, ceiling 80: the first to stop near the budget), only for a chat 4-06 flagged. |

Consumers run in the order of the config list. Put the cheap, high-priority ones first.

## 11. `QUEUE_CONNECTION=sync` (production today)

**Decision: the event-driven part requires a real queue.** On a `sync` queue outside `local`
and `testing`, the hook queues nothing and logs `gocha.ai_pipeline.skipped_sync_queue` once an
hour, the same gate push and transcription use. So turning the flag on in production today
cannot add a model call, or anything slower than one cache write, to sending a message.

What the flag still does on `sync`: the 5-minute sweep (a cron process, not a request) sends
its calls through the gate, so the money budgets, the ledger, the breaker and the admin page
work before 1A-02 is done.

On a real queue the hook runs after the response's transaction has committed and after the
broadcast, inside a try/catch that never reaches the sender (tests rethrow). For one send,
however many conversations it covers (a broadcast list: up to 255): one cache read (the shed
flag), one query for the conversation types, one cache write per conversation with a
consumer, and only for the conversations that open a new window one grouped query for the
busy rate, one read of the queue depth and one queue push each. `AiPipelineHardeningTest`
bounds the extra queries of a broadcast send at 3 whatever its size.

## 12. Catch Up and the sweep

- Flag off: the sweep and `chatJson` as shipped. No ledger rows, no breaker.
- Flag on: the pipeline refreshes briefs seconds after a message (same generator, prompt,
  `CatchUpBriefValidator`, table). The sweep keeps running every 5 minutes as the fallback: it
  finds fresh briefs and skips them, and picks up whatever a lost job, a full queue or the
  120 s rule left. Both paths pay through the gate, so one set of budgets covers them. With the
  flag on, failed attempts count toward the sweep's `max_calls_per_run` (40), and briefs in
  their failure cooldown are skipped (section 3). With the flag off failures do not count
  there, as shipped: the hourly call budget bounds them.
- **Overall summary (4-05), flag on only.** After the per-chat briefs, `gocha:catch-up-generate`
  runs `CatchUpOverviewGenerator::refreshDue` (own cache lock, at most `catch_up.overview.max_per_run`
  10 calls and 60 s per run): for each reader with at least 2 briefs whose overview is missing or
  older than their newest brief and older than 15 minutes, one call through `AiGate::run` as
  `catch_up_overview` over **the reader's per-chat summaries and item reasons only, never message
  text** (newest 12 chats they are still in), sent as one marked `PromptBuilder::dataJson()` block
  (4-04: summaries are model output, names are chosen by members). Unchanged briefs (sha256 fingerprint of ids and times)
  cost nothing. Stored in `catch_up_overviews` only if the reader still allows it and every source
  brief is unchanged (brief rows locked). With the flag off nothing is written and the app shows the
  shipped `briefing` line. Kill switch `GOCHA_CATCH_UP_OVERVIEW_ENABLED`.
- **The overview at read time (PR #118 review).** `GET /api/catch-up` reads it only through
  `CatchUpOverviewGenerator::current()`: null unless the flag and the kill switch are on, the
  reader's current `sourceBriefs()` are at least `min_conversations` and their fingerprint equals
  the stored `source_fingerprint`. `sourceBriefs()` takes only chats the reader may open
  (`Conversation::scopeListedFor`: a participant row, a broadcast list only for its owner) and drops
  any brief one of whose `source_message_ids` the reader can no longer see
  (`CatchUpItemVisibility::visibleMessageIds`: deleted for everyone, hidden by the reader, sender
  blocked either way or no longer allowing Catch Up). So a block, a deletion for everyone or leaving
  a chat hides the overview at once. A stale row is deleted on read (only if no newer one was written
  meanwhile), so the next sweep writes it again; the flag or the kill switch only hides it. Deleting
  a brief (nothing left to summarize, a broadcast recipient's brief) deletes the reader's overview
  too. The `open` reasons in the overview prompt come from the configured item source and pass
  `CatchUpItemVisibility`. `dueReaderIds` counts only briefs `sourceBriefs()` would use, skips
  readers with fewer than `min_conversations`, and also returns an overview past the refresh time
  that was written from another number of briefs. Every paid overview call counts toward
  `max_per_run`, also one whose answer was discarded (`DISCARDED`).
- **When a brief is written again (PR #118 review).** Each brief stores `source_message_ids` (the
  messages its prompt showed) and `source_hash` (sha256 of the prompt entries, ref and text,
  transcripts included only where the reader may see them and the sender allows it). The sweep and
  the pipeline skip a brief whose hash is unchanged: a transcript row that only got a translation,
  or a transcript this reader may not see, costs nothing; a message that left the reader's view
  changes the set, so the brief is written again without it. Briefs from before keep the earlier
  rule (newest message id, transcript arrived since) until they are next written.
- **Broadcast lists (PR #118 review).** A broadcast list is only open to its owner, so only the
  owner gets a brief of it: the sweep skips recipients' participant rows, `refresh()` asks
  `Conversation::allowsParticipant` and deletes a brief it may not keep, and the read paths
  (`GET /api/catch-up`, `CatchUpItemVisibility`, `sourceBriefs()`) use `scopeListedFor`. Migration
  `2026_12_12_000001_delete_broadcast_recipient_catch_up_briefs` deletes recipients' briefs written
  before (rows only; the same file is on main and phase/3).
- **What a brief may contain, flag on and off**: the reader's latest 20 visible messages, and of
  those only the ones whose sender agreed to AI (`AiConsent`). Since 4-05 a voice note carries its
  finished transcript (cut to 1500 characters) when its sender allows `transcription` and the reader
  may see transcripts; otherwise it stays "[Voice message]". Visible means: not deleted for
  everyone (`deleted_at`; the body stays on the row), not deleted by the reader for themselves
  (`message_hides`), and not from someone blocked in either direction
  (`UserBlock::hiddenUserIdsFor`, the same rule as search and push). `CatchUpPrivacyTest`.

## 13. Turning it on (owner)

1. 1A-02 done: `QUEUE_CONNECTION=redis`, `gocha-ai` RUNNING (`provision-runtime.sh --apply`).
2. Check `gocha.ai_pipeline.prices` against the provider's price page; set the budgets the
   client approved (`GOCHA_AI_BUDGET_*`).
3. Staging first. Staging starts with `QUEUE_CONNECTION=sync` and no scheduler cron, so on its
   own the flag would only change the sweep, and the sweep does not run there. In the staging
   `.env` set `QUEUE_CONNECTION=redis` and `GOCHA_AI_PIPELINE_ENABLED=true`, run
   `provision-staging.sh --apply` (it now writes `gocha-staging-ai`, the `ai` worker, next to
   `gocha-staging-queue`; not run on any server yet), then `php artisan config:cache` and
   `queue:restart`. Run `gocha:catch-up-generate` and `gocha:ai-reservations-expire` by hand
   when the rehearsal needs them. Staging may hold a copy of production data: only enable it
   there with an OpenAI key the owner agreed to use for that. Watch `/admin/ai` for a week
   (cost per active user, queue depth).
4. Production the same way. Off again: set the flag to false and `config:cache`; queued jobs
   then do nothing.

## 14. Not in 4-01

- Only Catch Up is a consumer (4-03 later added the retrieval indexer, off by default). No new AI output.
- Gocha AI chat, translation, transcription and business drafts keep their hourly call budgets
  and are not in the ledger yet (the breaker does cover them while the flag is on).
- No pruning of `ai_usage_ledger` / `ai_budget_counters` (small rows; add a yearly prune with 4-11).
- The provisioning script changes (`gocha-ai`, `gocha-staging-ai`) are not run on any server.
- Thresholds (windows, depths, breaker numbers, budgets) are untested against real traffic.

## 15. Attention and follow-up detection (4-06)

Off by default: `GOCHA_ATTENTION_ENABLED=false`, and it only works with the pipeline flag on
(`AttentionSignal::enabled()`). With either off, the prompt, the stored briefs, `GET /api/catch-up`
and the routes are exactly as 4-05 left them. The same holds per reader for a reader below consent
version 2 (`AttentionItemSource::activeFor`): exactly the 4-05 response (no `signal`, `dueOn` or
`dismissKey`, no resolution rules, no dismissals) and both dismissal routes are a 404.

**Three signals**, per reader: `question` (someone asked the reader something, unanswered),
`promise` (the reader said they would do something, still open), `deadline` (a date the reader has
to meet). They map onto the two kinds the tab has: question is `needs_attention`, promise and
deadline are `follow_up`.

**Where it runs, and what it costs.** In the per-chat brief call that already exists (one call per
chat per reader, `CatchUpBriefGenerator`, feature `catch_up`), not in a call per message. With
detection on, `CatchUpBriefPrompt` writes the day of every line next to its reference and "Today"
above the data, and the answer's items are `{signal, reason, messageId, dueOn}` instead of `{kind, ...}`.
Extra cost per brief: about 250 input tokens (the longer instructions and the days) and about 15
output tokens per item, inside the `catch_up` estimate and its 600 output tokens. No new model
call, no new budget. The brief's source hash does not know about detection, so turning the switch
on or off rewrites nothing: a chat gets signals with its next brief.

**The day stamp is ours.** The day sits in the structured part of the line with the `m<id>`
reference, before the sender: `[m12] (Thu 2026-03-12) Bob: text` (`PromptBuilder::entries`, entry
`day`, which only takes a plain "Thu 2026-03-12" written by our code). A date a member types stays
inside the untrusted text, after the real stamp, so a sender cannot forge the day of their own
message. With detection off the day is dropped and the lines are byte for byte the 4-05 ones.

**Consent.** `attention` needs consent version 2 (`feature_versions`). The detection prompt asks the
model to classify every line, so a reader's brief uses it only when the reader
`canTrigger(attention)` **and every other sender whose content is in that prompt**
`canProcessContentOf(attention)` (`CatchUpBriefGenerator::attentionContext`, PR #122 review).
Otherwise that brief uses the plain 4-05 prompt (no days, no "Today", no signals in the shape) and
gets no signals; one version-1 member in a group turns detection off for the briefs whose prompt
shows their messages. On top of that a signal is only kept when the sender of its message `canProcessContentOf(attention)`
(checked when validated, again under the row locks before the brief is stored, and again at read
time), and only shown to a reader who `canShowOutputTo(attention)`. Where that fails the item
stays what it would have been in 4-05: a plain item without a signal. Until the lawyer approves
the version 2 wording nobody holds version 2, so the switch alone shows no signal to anyone.

**Checked against our rows, not the model's word** (`CatchUpBriefValidator` with an
`AttentionContext`): the message reference must be one the prompt showed (4-04, unchanged); a
question must cite a message of someone else and a promise one of the reader's own, otherwise the
item is dropped; `dueOn` must be a real date from the day before its message to 366 days after it,
otherwise it is no date. Without the context (detection off) `signal` and `dueOn` are unknown
fields and the answer is refused.

**Resolution** (`AttentionResolution`, plain rules at read time, no call):

- question, private chat: gone as soon as the reader has written a later message in that chat, and
  it stays gone even if a later brief names it again. Only messages the reader wrote count: a call
  log (`call`) and an order or reservation card are written by the server with the reader as
  sender and answer nothing.
- question, group: a later message of the reader hides it only until the brief has been written
  again with that message in it (the message changes the prompt, so the pipeline or the next sweep
  does that); after that the model's answer stands, because in a group the reader may have written
  about something else.
- deadline: gone after its date plus `deadline_grace_days` (1; dates are UTC, the reader's time
  zone is unknown). A deadline without a date has no rule.
- promise: no rule. It goes when a later brief no longer names it (the prompt says to leave out
  what was done), or when the reader dismisses it. Replies are not stored on the server, so
  "replied to that message" cannot be a rule.

**Dismissals.** Table `catch_up_item_dismissals` (reader, conversation, message, `signal`; unique
on reader + message + signal; ids only, no text). `signal` is the item's `dismissKey`: the signal,
or the kind for an item without one. `AttentionItemSource` (the configured
`gocha.catch_up.item_source`) drops a dismissed item whenever a brief names it again, also when
the later brief names it without a signal or with one (`AttentionSignal::equivalentKeys`); another
signal on the same message stays. `POST /api/catch-up/dismissals {messageId, signal}` and
`DELETE /api/catch-up/dismissals/{messageId}/{signal}` (undo), 60 per minute per user. A reader
can only dismiss an item that is in their own Catch Up now (from their briefs, unresolved, passing
`CatchUpItemVisibility`); anything else, including another reader's item, a message that does not
exist, the switch being off and a reader below consent version 2, is the same 404. The write asks
consent again from the database with the reader's and the sender's user rows locked
(`stillAllowsContentOf(..., lock: true)`, the 4-02 pattern), so a dismiss racing a withdrawal is
either refused or written before the withdrawal's time and deleted by its purge. It is an
`insertOrIgnore`: two at once (double tap, two devices) are one row and two successes. Undo
deletes only the reader's own row.

Rows are deleted (PR #122 review: a row exists because the model classified a message, so it goes
with the message's sender as well as with its reader):
- when a person withdraws AI consent (`CatchUpDismissalPurger`, up to the withdrawal time): their
  own rows, and every reader's rows on messages they sent;
- when an account is deleted: the same two sets, inside the deletion transaction;
- when a message is deleted for everyone: every reader's rows on it, in the same transaction as
  its transcript (the message row stays with `deleted_at`, so the foreign key does not cascade);
- by foreign-key cascade when a message, chat or user row is really deleted (account deletion
  deletes the person's messages). There is no endpoint that deletes a whole chat today.

**Response** (`schemaVersion` stays 2; fields are only added, and only while detection is on for
the reader, consent version 2 included): each
item of `needsAttention` / `followUp` also has `signal` (`question|promise|deadline|null`), `dueOn`
(`YYYY-MM-DD|null`) and `dismissKey` (`null` when the item has no message). Resolved and dismissed
items are also left out of the shipped `attention` list, the per-chat counts and the overall
summary's input.

**Measuring it** (`php artisan gocha:ai-eval attention`, `AttentionEvaluator`). The labelled set is
`app_gocha/resources/ai-eval/attention.json`: made-up conversations in English, Spanish, Arabic and
Hebrew, each with the signals a person marked as open (`expected`). A case goes through the same
prompt, validator and resolution rules as production; a finding counts when signal and message
both match. The command prints true and false positives, misses, precision and recall per signal
and per language. Default is offline: it replays the hand-written `recorded` answer of each case,
sends nothing, and so checks the harness and the rules, not the model (two recorded answers are
wrong on purpose so the numbers are not all 1.00). Only `--live` calls the provider (paid, the
fixture text only); it has **not** been run. `AttentionEvaluator` is exempt from the consent
architecture test because it only sends made-up text, so that is pinned at the callers too: only
`AiEvalCommand` may reference it (`AiConsentArchitectureTest`), and the command refuses `--live`
in production and for a `--fixture` whose real path is not under `resources/ai-eval/`. `--enforce` fails the command below
`gocha.attention.eval.thresholds`, which are placeholders (precision 0.80, recall 0.70) until agreed
with the client. Before release: grow the set (20 cases today), run `--live` with the owner's key,
agree the thresholds, then turn the switch on.

**Known limits:** the overall summary (4-05) can still mention an item the reader dismissed (or
that a rule resolved) until one of its source briefs changes and it is written again; it is not
rewritten on a dismissal (L9 of the PR #122 review, deferred).

**Not built:** a deterministic rule for promises, the reader's time zone for deadlines, and signals
on briefs written before the switch was turned on (they come with the next brief).

## 16. "Find it" (4-08)

Find a message, file, photo, voice note or link in your own chats, by asking Gocha AI ("the PDF
Sara sent last month") or from search, and open the original message. **Built, off.** It needs
its own switch `GOCHA_AI_FIND_IT_ENABLED`, the pipeline flag and `GOCHA_AI_RETRIEVAL_ENABLED`
(`FindIt::enabled()`; `/api/meta` carries `findIt: {enabled: true}` only while it is on, and no
`findIt` key at all while off, so the off response is exactly as shipped). The asker must allow `assistant_chat` and
`retrieval_index` (consent version 2, `FindIt::availableFor`). With anything off, Gocha AI chat
(`chatText`, hourly budget, `{reply, correlationId}`) and search are exactly as shipped.

Code: `app/Services/GochaAi/FindIt/` (`FindIt`, `FindMessagesTool`, `FindItResults`),
`GochaAiChatService::replyWithFindIt`, `Ai/Tools/ToolTranscript`,
`MeteredOpenAiClient::chatToolsFor`, `FindItController` (`POST /api/ai/find`).

**The tool.** `find_messages`, `readOnly`, registered per turn in a `ToolRegistry` (so it runs
inside `ToolSideEffectGuard`). Fixed schema, every field required: `query` (string, 200),
`sender` (string or null, 80: a name as said, or "me"), `sentAfter` / `sentBefore`
(`YYYY-MM-DD` or null; other values, or dates more than ten years back or in the future, are
ignored), `kind` (`file|photo|voice|link|null`). **Wire schema:** `ToolRegistry::definitions()`
sends `strict: true` with `ToolRegistry::wireSchema()` of that schema: only `type`,
`properties`, `required`, `additionalProperties`, `items`, `enum`, `description` and `anyOf`, at
every depth; `maxLength`, `minLength`, `pattern`, `format`, `minimum`/`maximum`, `maxItems` and
any other keyword are dropped, every object lists all its properties in `required` with
`additionalProperties: false`, and a property that was optional becomes nullable. The limits stay
on our side: `ToolRegistry::call()` checks every argument against the full schema
(`JsonSchema::conforms`), so an over-long argument is refused before the tool runs. It calls `RetrievalSearch::search` as the
person in `ToolContext` (memberships now, hits checked against `messages`, sender consent). A
name is matched only against people in the asker's own searchable chats, and only on what the
asker is shown for them: `chatDisplayName()` (the business name for a business profile) and the
public username, never the private `name` behind a business profile. A sender filter that finds
nothing returns one neutral note (`no_matching_messages_from_that_sender`) whether the name
matched nobody or matched someone with no results, so the tool does not reveal who is in the
asker's chats. Nothing names a user id or a chat. Every hit is checked again by `FindItResults::visible` (below) and, while
`index_before_consent` is false, only messages sent after their sender agreed to version 2 go to
the model (the owner's interim rule for the index, applied to the model path too; search results
the person sees themselves keep the 4-03 keyword rule). At most 8 results per call, each
`{ref: "m<id>", chat, fromUser, sender, kind, sentOn, text}`; the person's own messages are a flag,
not a name. Results go back as the tool message through `ToolResult::forModel()` (cleaned,
JSON-encoded data).

**The loop.** One Gocha AI turn = at most `max_tool_rounds` (2) calls that offer the tool plus one
that offers none, each through `AiGate::run('assistant_chat', …)` (consent, breaker, budgets,
ledger, tier) and `chatToolsFor` (JSON mode, `parallel_tool_calls: false`, one attempt). The
prompt is a `BuiltPrompt` (fixed system prompt, `Today` param, history, request, profile data);
the rounds live in a `ToolTranscript` that only holds the model's re-encoded calls and
`forModel()` answers, and the references the tool returned. The registry still caps calls per
turn (4) and refuses unknown tools and bad arguments; a refusal becomes a failure code for the
model, never an error for the person. No tool runs inside a transaction.

**The answer.** `{reply, messageRefs}`, checked by `OutputValidator::json()` with the tool's refs
as the only accepted references (`$toolReferences`). Reading it (`decodeAnswer`): only `reply`
(a string) and `messageRefs` are kept, other keys are ignored. Without a tool round nothing can be
cited, so the reply stands and any refs are dropped. After a tool round **a ref the tool did not
return is dropped** (the answer is kept while `reply` is there; at most 10 refs). An answer that
does not parse (cut at `max_completion_tokens`, `finish_reason: "length"`, or broken) shows the
`reply` string only when it can be read safely from the start of the object (`{"reply": "...` or
`{"messageRefs": [...], "reply": "...`), with "..." when it was cut, and the refs only if their
list came whole; otherwise the fixed apology (with the tool's results as cards). **Raw JSON is
never shown.** `max_tokens` stays 600, the same as plain chat: the `assistant_chat` reservation
caps output at 600 anyway (`ai_pipeline.features.assistant_chat.max_output_tokens`), raising it
would raise every turn's estimate, the JSON envelope costs some 20 tokens, and a cut answer now
ends softly. Once a tool ran, links in the reply become `[link]` and HTML is taken out (other
people's text was in the prompt); without a tool round the shipped rules stay. Cited messages are
checked again and returned as cards built from the database (`findIt.messages`: `messageId`,
`conversationId`, `conversationName`, `isGroup`, `senderName`, `isOutgoing`, `type`, `fileName`,
`snippet`, `sentAt`), at most 5; the text never carries a jump target.

**System prompt.** Both prompts are built from one base (`GochaAiChatService::basePrompt()`): the
shipped plain prompt (including "If you are unsure, say so. Do not invent live prices, inventory,
or booking confirmations." and the local-recommendations line) is byte-identical, and the Find it
prompt is that base plus the Find it lines plus the style rules. A test pins the plain prompt to
the byte.

**Soft ends.** Budget or breaker refusal: the tool's results so far as cards with "Here is what I
found in your chats.", or "I am busy right now…". Consent refused mid-turn: the consent sentence,
no cards. A rejected answer or an empty or failed call after a tool round: the tool's results
with the fixed sentence; with no results, the shipped apology (or 503 for a failure before any
result, as shipped). **A request OpenAI refuses** (a 4xx other than 401/403, 408 and 429, for
example a 400 for a tool schema strict mode does not take) ends softly with the apology (or the
tool's results), logged as `gocha.ai.find_it.request_rejected` with status and error code, never a
503 for the whole chat: plain chat sends no tools and would not hit it. Outages, timeouts and
401/403 answer as plain chat does today.

**Read-time check** (`FindItResults::visible`, for the tool, the cards and search): the shared
`CatchUpItemVisibility::visibleMessageIds(reader, ids, retrieval_index)` (chat still open to the
reader via `listedFor`, broadcast lists owner-only; not deleted for everyone; not hidden by the
reader; sender not blocked either way; sender allows retrieval) and the chats retrieval searches
(not hidden or locked).

**Search.** `POST /api/ai/find {q}` (20/min; 404 while off; 403 `AI_CONSENT_REQUIRED`):
`RetrievalSearch` (10 results), each checked by `FindItResults` and shaped as a card. No chat
model is called; the question is embedded through the gate as `assistant_chat`. In the app the
search screen shows a "Find it" section (only with `findIt.enabled` and consent version 2): a row
that runs it on request (each run is a paid lookup, so not on every keystroke) and "Ask Gocha AI",
which sends the question to the Gocha AI chat. Results and AI cards open the chat at the message
with the 4-05 jump (`ChatDetail` `messageId` + `jumpAt` + `jumpSource: 'findIt'`, `jumpHold`).

**Accepted race.** The reply text is written by the model from the tool results of this turn; a
message deleted (or hidden, or its chat left) while the turn runs may still be described in that
text. The cards are re-checked by `FindItResults::visible` after the answer, so a message that
left the asker's view is never shown as a card or opened from one.

**Cost.** A Find it turn is 1 to 3 chat calls (at most `max_tool_rounds` 2 with tools plus one
without), each with the tool results in the prompt, plus one embeddings call per tool run; all of
it is paid as `assistant_chat`. For a person Find it lets in, every Gocha AI turn (also one that
calls no tool) moves from the shipped hourly call budget to the `assistant_chat` daily budget
(`GOCHA_AI_BUDGET_ASSISTANT_DAILY_MICROS`, 2,000,000 micros, `estimate_micros` 1,000 per call),
with its share of the global budgets.

**Language.** The fixed sentences of the soft ends (found, busy, apology, consent) and the tool's
notes are English only; the model answers in the person's language, the fallbacks do not.

**Before the flag goes on.** Not tested against OpenAI: the strict wire schema, the tool loop and
the JSON answer have only met a fake. **A real staging call is still required** (one turn that
calls `find_messages` and one that does not, checking the request is accepted and the answer
parses) before `GOCHA_AI_FIND_IT_ENABLED` is turned on anywhere.

**Not done.** Not run against a real model; search quality unmeasured (no evaluation set yet);
text inside shared documents is still not indexed (file names only); the lawyer question of
section 9 of `ai-retrieval.md` (pre-consent messages) also covers what Find it hands the model.
Tests: `tests/Feature/GochaAiFindItTest.php`.

## 17. Suggested replies (4-07)

Off by default: `GOCHA_SUGGESTED_REPLIES_ENABLED=false`. It needs the pipeline flag (the call is
paid through the gate) and, to have anything to do, `GOCHA_ATTENTION_ENABLED` (4-06 does the
flagging). With the switch or the pipeline flag off both routes are a 404, nothing is read, called
or stored, and no other response changes. Code: `app/Services/SuggestedReplies/`,
`SuggestedReplyController`, table `suggested_replies`.

**What it is.** Up to three short replies the reader could send to a question that is still open
in a chat, shown as chips above the composer. A tap sends one, touch and hold puts it in the
composer to edit, a close button hides them. **Nothing is ever sent by the server.**

**Only for flagged chats.** "Flagged" is exactly the 4-06 list: the reader's Catch Up brief of that
chat names an item with the `question` signal that is not resolved, not dismissed and still
visible (`AttentionItemSource::itemsFor` + `CatchUpItemVisibility::filter`, the same code as the
tab). The newest such question is the one the replies answer. A "needs attention" item **without**
a signal does not count: it was never classified as a question (detection was off for that brief,
or the reader or its sender is below consent version 2, which this feature needs too), and it has
no resolution rule, so it would be paid for again after the reader had answered. Any other chat
costs a few queries and no call.

**Trigger: on request, not by a job.** `GET /api/conversations/{id}/suggested-replies`. The app
asks when the chat is opened and when its newest message changes, **and only for a flagged chat**:
while the feature is available to the reader, every row of `GET /api/conversations` and
`GET /api/conversations/{id}` carries `suggestedReplies: true|false` (the reader has an open,
not hidden question there whose sender allows the feature, and the reader's language has rules;
`SuggestedReplyService::flaggedConversationIds`, the same batched queries as the Catch Up list, no
model call). With the feature off or not agreed to, the field is absent and the rows are as before.
A chat Catch Up has just shown a question in also counts for 30 minutes on that device (the list is
loaded again later). The server checks everything again on the read; the flag only saves requests. Replies are only worth their
price when the reader is looking at the chat, and most flagged chats are answered or dismissed
without the reader ever opening the composer, so a pipeline consumer (the 4-01 sketch) would pay
for replies nobody sees. The call runs inside the request (one HTTP attempt, the OpenAI timeout of
20 s as the worst case; the breaker stops a slow provider). The request is separate from loading
the chat, so the chat never waits for it.

**Cache and invalidation.** One row per reader and chat: the question's `message_id`, the options,
and `source_hash`: sha256 over the reader's language, the question, the newest message the reader
can see in the chat, and every line of the prompt (ref and text; the style examples too). Each
read works out what the prompt would hold **now** and serves the row only when the question and
the hash are the same. So the row is stale, at once and without any hook, when: a newer message
arrives; a message of the prompt is deleted for everyone or hidden by the reader; a sender in it
is blocked (either way) or stops allowing the feature; the reader changes language. When the
question is no longer flagged (answered, dismissed in Catch Up, deleted, hidden, its sender
blocked or no longer allowing it) the row is deleted on that read.

A stale or missing row is made again by one call, with four brakes: at most one generation per
reader and chat per `min_refresh_seconds` (60; inside it the read shows nothing), a cache lock per
reader and chat (two devices pay once), at most `max_in_flight` (2) calls of one person running at
once (cache locks `suggested-replies:inflight:{user}:{0|1}`; a third chat gets nothing now and asks
again with its next message), and a failure memory (an unusable answer is not asked for again for
the same prompt for `failure_cooldown_seconds`, 900). The window is **not** on the row: the row is
deleted when the context goes (language flipped, a block, the question left the view), by a delete
for everyone and by purges, and each of those would otherwise allow an immediate new paid call. The
time of the last call that went out is kept in the cache, `suggested-replies:last:{reader}:{chat}`
(set when the gate lets the call through, TTL the window plus 5 s). A refusal of the gate (budget,
breaker, consent) is not remembered. The route is limited to 30 requests a minute per user.

**Hiding.** `DELETE` on the same path sets a cache marker
`suggested-replies:dismissed:{reader}:{chat}:{question}` for `dismissal_ttl_seconds` (7 days) and
deletes the row (no model output is kept). For that question nothing is shown or made again,
whatever arrives later, also after a delete for everyone or a purge removed the chat's rows (the
marker holds no text, so purges leave it); a new question starts fresh. It does not dismiss the item
in Catch Up. Nothing to hide (no row, no open question) is a 404. Why the cache and not a table:
production's cache is the file store, which does not evict before the TTL; if a marker is lost
anyway (cache cleared), the cost is one more call and the chips coming back once, nothing private.

**Cost per suggestion.** One call on the cheap tier: about 350 tokens of instructions and data
rules, the newest 8 visible messages (each cut to 500 characters) and 5 style lines (200), so
typically 700 to 900 input tokens and 40 to 90 output tokens (cap 300): about 150 to 200
micro-dollars on `gpt-4o-mini` ($0.0002). The reservation is the worst case of the prompt's bytes
(up to about 4 000 micro-dollars for 8 full-length messages in a 4-byte script) and is corrected
when the call settles. Budgets: feature `suggested_replies`, `GOCHA_AI_BUDGET_REPLIES_DAILY_MICROS`
(start value $0.50 a day, about 2 500 suggestions), priority low and ceiling 80, so it is the first
feature to stop when the global day reaches 80%; the reader's own daily budget applies as well.

**Consent** (`AiConsent`, feature `suggested_replies`, version 2 in `feature_versions`, chosen as
for `attention`: it is new always-on processing of other people's messages):

- the reader must `canTrigger` it, and must still be shown Catch Up output (the flag comes from it);
- the **sender of the question** must allow it, otherwise nothing is made;
- **other senders' lines are left out** of the prompt unless they allow it (`filterMessages`). 4-06
  drops detection for the whole brief in that case because its prompt asks the model to classify
  every line; here a line is only context, so leaving it out takes that person's content out
  completely and the rest still works;
- everyone whose line is in the prompt, and the reader, are asked again with their user rows locked
  before the row is stored (the 4-02 pattern), and the question's message row is locked and must
  not be deleted. A withdrawal or a deletion that races the call either comes first (nothing is
  stored) or after the commit (its purge deletes the row).

Until the lawyer approves the version 2 wording nobody holds version 2, so the switch alone shows
no suggestion to anyone.

**The prompt** (`SuggestedReplyPrompt`, 4-04 rules). Fixed system prompt; `Reply language` and
`Answer to: m<id>` as plain parameters; the chat lines as untrusted entries; and a second block
with up to 5 of the reader's own earlier typed messages of this chat, also untrusted, "only as
examples of how the viewer writes" (tone). No transcripts of voice notes, no attachments. The
language is the reader's profile language (`users.language`, as for translation), also when the
chat is in another one.

**The answer** `{"language": "xx", "replies": ["..."]}` is checked by `SuggestedReplyValidator`:

- refused as a whole: another shape, more than 6 strings, or a `language` that is not the one asked;
- an option is dropped when it is empty or longer than 120 characters (the prompt asks for 80),
  holds a link, HTML or a forbidden character (the shared `OutputValidator` rules; no link is
  allowed, also not one from the chat), is mostly in another script than the language asked, starts
  like a transcript line (`Bob:`, `You:`, `[m12]`, a data marker: it would read as someone else
  speaking), repeats another option, or would **pay or promise money, order or book, or share a
  location, an address, a code or a long number** (`SuggestedReplyRules`: word lists for the eight
  app languages, currency signs, digit runs);
- at most three are kept. An answer with none left is stored as "none", so it is not paid again.

**Limits of that check.** The word lists are a second line behind the prompt, not a classifier:
they over-block ("I will address that" is dropped for "address"; "in order to" and "book club" for
the order list, "bucket" and German "Zahlen" (numbers) for the money list, all kept as expected drops
in the cases `en-known-overblock` and `de-known-overblock` so a change to the lists shows there) and
a paraphrase without a listed word passes. A reader whose profile language is not one of the eight gets no suggestions. "Speaks
for someone else" is only caught in the shape of a sender label. That is why a suggestion is never
sent without the reader's tap and goes through the normal send path with its own checks.

**Never auto-sent.** `SuggestedReplyService` reads messages and writes only `suggested_replies`
(and the gate's ledger). The app sends a tapped option with `POST /api/conversations/{id}/messages
{text}`, the same call as typed text: no suggestion id, no flag, no bypass. Which option was used
is not recorded.

**Privacy.** Rows are per reader and only ever read for the signed-in reader. Each read checks the
chat again (`Conversation::allowsParticipant`: a participant row, a broadcast list only for its
owner), so a person outside the chat, one who left and a broadcast recipient get the same 404 as
the switch being off. Rows are deleted:

- when a person withdraws AI consent (`SuggestedReplyPurger`, up to the withdrawal time): the
  replies suggested to them, and every reader's rows in the chats they wrote in (the table is a
  cache, so the whole chat's rows go, as with briefs);
- when an account is deleted: the same two sets, plain deletes inside the deletion transaction;
- when a message is deleted for everyone: the rows of its chat, in the same transaction;
- when a person leaves a chat or is removed from it (broadcast `removeParticipant`; a
  `ConversationParticipant` model delete does it too, for group leave once it is built): their rows
  in that chat (`ConversationParticipant::forgetSuggestedReplies`);
- by foreign-key cascade with the user, the chat or the question's message row.

The interval and dismissal markers are not deleted by these: they hold only ids and expire.

**Locks** (orders.md section 5). `store()` takes the conversation (shared), the users in the prompt
and the reader (`FOR UPDATE`), then the question's message (`FOR UPDATE`). A delete for everyone
now locks the conversation (`FOR UPDATE`) before its message; it locked the message first and wrote
the conversation last, which deadlocked against a store holding the conversation and waiting for the
message (PR #125 review; `SuggestedRepliesConcurrencyTest` forces that interleaving on MariaDB and
checks `Innodb_deadlocks`). A group-post action (`GroupPostService::act`) locks the actor's user row
(shared) before the post, for the same reason: its response insert takes that user lock anyway. A
store that still loses a race (lock wait timeout, deadlock victim) is logged and answers the soft
empty response, not a 500.

**App.** `SuggestedRepliesRow` above the composer in `ChatDetailScreen` (one code path, web and
native): the design-system `Chip` per option and a close button, nothing rendered without
suggestions. `src/chat/suggestedReplies.ts` decides when to ask (a server chat the user can write
in, AI on, flagged, the newest message delivered and not the user's own) and what may be shown (only
while the newest message is the one they were fetched for). A 404 with `code: SUGGESTED_REPLIES_OFF`
(switch off, or the reader has not agreed to the wording) stops the asking on that account for ten
minutes; any other 404 (no access to that chat) only for that chat. Each chip also offers "Edit" as
an accessibility action, the same as touch and hold.

**Measuring it** (`php artisan gocha:ai-eval suggested-replies`, `SuggestedReplyEvaluator`). The set
is `resources/ai-eval/suggested-replies.json`: 25 made-up chats in the eight languages, each with a
hand-written `recorded` answer and what must come out (`expected`: how many options are kept, which
rule drops how many, or that the answer is refused). Offline (the default) it replays the recorded
answers through the real prompt builder and validator, sends nothing, and reports any case that
does not come out as expected (`--enforce` fails on one), so it checks the rules, not the model.
`--live` sends the made-up chats to the provider and only counts kept and dropped options; it has
**not** been run. The same pins as 4-06 apply: only `AiEvalCommand` may reference the evaluator,
and `--live` is refused in production and for a fixture outside `resources/ai-eval/`.

**Not built, known limits:** the app does not ask again when a brief flags the chat while it is
already open (the next message or reopening the chat does); no use counts; the reader's time zone
and voice-note transcripts are not in the prompt; replies are in the profile language even when
the chat is in another; quality is unmeasured until `--live` is run with the owner's key.

## 18. AI ordering (4-09)

Ask Gocha AI to order from a business or book a service; it prepares a **draft** the person
reviews. **Built, off.** Own switch `GOCHA_AI_ORDERING_ENABLED` plus the pipeline flag
(`AiOrdering::enabled()`); the person must allow `assistant_chat` (`AiConsent`). With either off
no tool is offered and Gocha AI chat (request, prompt, response keys, hourly budget) is exactly as
shipped; with Find it on and ordering off the request is the 4-08 one to the byte.

Code: `app/Services/GochaAi/Ordering/` (`AiOrdering`, `OrderingTurn`, `OrderingBusinesses`, the
four tools, `OrderDraftWriter`), `GochaAiChatService::replyWithTools` (the 4-08 loop, now shared),
`Business/BusinessDirectory` (the directory query, shared with `GET /api/businesses`).

**Tools** (all through `ToolRegistry`, so inside `ToolSideEffectGuard`; fixed schemas, every field
required, strict wire schema as in section 16):

| Tool | Mode | Arguments | Returns |
|---|---|---|---|
| `search_businesses` | read-only | `query` (100) | up to 8 `{businessId, name, category, address, description}` |
| `get_catalog` | read-only | `businessId` | `{business, currency, items[{itemId, type, name, description, price, soldOut, durationMinutes, options[{group, required, selection, values[{valueId, name, extra}]}]}], more}`, up to 40 items |
| `draft_order` | draft-only | `businessId`, `lines[{itemId, quantity 1..99, optionValueIds[]}]` (20), `fulfilment` (`pickup|delivery`), `address` (300 or null), `note` (500 or null) | a draft or a failure code |
| `draft_reservation` | draft-only | `businessId`, `itemId`, `date` (`YYYY-MM-DD`), `time` (`HH:MM`), `partySize` 1..50, `note` | a draft or a failure code |

- **Which businesses:** the public directory query (approved only: never a draft, pending,
  rejected, unpublished or suspended listing), minus the person's own businesses and those with a
  block either way with the owner, which is the set `BusinessListingPolicy::placeOrder` allows.
  Anything else answers `not_found`, like an id that does not exist.
- **Which items:** `CatalogService::publicItems` (available, not deleted), the list behind the
  public catalog route. Prices are the catalog rows'.
- **No argument names a price, a total, a fee, a status or a user.** An extra key is refused by
  the schema check (`invalid_arguments`). The acting user is `ToolContext`, set by our code.
- A draft may only name items a `get_catalog` call **of the same turn** returned for that business
  (`OrderingTurn`): `catalog_not_read`, `item_not_in_catalog`, `item_not_orderable`,
  `item_not_bookable`. Delivery without an address is `address_needed`: the model must ask.
- There is no tool that submits, confirms, pays, cancels or sends a message, and none can be
  registered (4-04 modes and name prefixes).

**How a draft is made without the AI being able to write anything else.** A draft tool writes
nothing: it runs inside the guard and returns a `ToolDraft` (the request, checked read-only).
After the tool has returned, `GochaAiChatService` hands that draft to `OrderDraftWriter`, the one
place on the AI path that stores anything, and it can do one thing:

- **Order:** `CommerceService::placeOrder($user, $business, [..., 'draft' => true])` with no chat.
  That is the Phase 3 `draft` state (`orders.md` section 3) through the one service every order
  uses: same lock order, stock under the lock, open-orders cap, business and block checks, option
  checks, payment terms, prices copied from the catalog rows, idempotency (key `ai:<hash of the
  turn>:<n>`). It holds stock and expires on the payment window like a draft made through the
  order route, is not listed or shown to the business, and has no chat, no card message, no push
  and no PaymentIntent. A refusal of the service goes back to the model as its code in lower case
  (`out_of_stock`, `item_unavailable`, `invalid_options`, `too_many_open_orders`,
  `payments_unavailable`, `forbidden`, ...), never its message.
- **Reservation:** nothing is stored. Reservations have no draft state: a stored reservation is
  `requested`, visible to the business, and holds a slot. Adding a state would change the pinned
  reservation machine and let a model hold slots, so the draft is a **proposal**: the service's
  name, duration and price read from the catalog, with the date, time, party size and note. The
  date and time are wall-clock values (the server does not know the person's time zone); the real
  request checks the moment and the slot.

The model is told the stored order's own lines and total (or the code) and "Nothing was ordered,
booked, sent or paid". The drafts of a turn reach the app from `OrderingTurn`, never from model
text; the answer format stays `{reply, messageRefs}`.

**Where the card shows and how it moves forward.** The response carries `ordering: {drafts}`
(only while ordering is on for this person):

- `{kind: "order", id, card}`: `card` is the Phase 3 customer order card of a draft
  (`OrderCardPresenter::forOrder`: Place order, Cancel order, "Not sent to the business yet").
  The app shows it under the answer in Gocha AI chat, labelled "Draft · review before paying",
  and rereads it from `GET /api/orders/{id}` (`card`, new for the customer's order routes). The
  buttons are the normal ones: **Place order** is `POST /api/orders/{id}/submit`, which may now
  name the person's business chat (`conversationId`); the order then gets its one card there,
  written after the commit like a new order's, so the business sees and is notified as for any
  order. **Pay** is the normal payment hook (web sheet; native answers unavailable; disabled with
  "Payments are coming soon" while payments are off). **Cancel order** is the normal cancel.
- `{kind: "reservation", proposal}`: the app draws a draft card ("Draft · review before
  sending") whose one button opens the normal `ReservationSheet` filled in. The person sends the
  normal `POST /api/businesses/{id}/reservations`, and the card lands in the business chat.

Nothing reaches the business until the person taps. The Gocha AI chat is kept on the device, so
the draft card is too; the order itself is in the person's order history on any device.

**Caps.** One draft per turn (`drafts_per_turn`, also when one model answer asks for two) and
`drafts_per_hour` (6, `GOCHA_AI_ORDERING_DRAFTS_PER_HOUR`) per person, counted for orders and
proposals alike (`one_draft_per_turn`, `draft_limit_reached`); the hourly allowance is read once
per turn, outside the guard. On top: the open unpaid orders cap (5), 4 tool calls and
`max_tool_rounds` 3 per turn (find the business, read its catalog, draft), then one call without
tools. Every model call is `AiGate::run(assistant_chat)`: a turn costs 1 to 4 calls.

**Untrusted text and its limit.** Business names, descriptions, addresses and catalog text are
the owners' words. They reach the model only as cleaned JSON in tool messages
(`ToolResult::forModel`), the system prompt says they are data, and once a tool ran links in the
reply become `[link]`. What the server guarantees whatever the model does: at most one draft per
turn; every item belongs to one approved business whose catalog the turn read; prices and totals
are the database's; nothing is sent, placed or paid; the card shows the real business, items and
total, and says it is a draft. **What it cannot guarantee:** that the draft is what the person
meant. A model that fully obeys an injected text (reads another business's catalog and drafts
there, or adds items) gets a draft, which holds that stock until it is cancelled or expires
(15 minutes). The control is the person's review of the card; the model's words ("ordered",
"paid") change nothing. `GochaAiOrderingTest` has both cases.

**Soft ends.** A draft already made is always returned, also when a later model call fails, the
budget refuses or the answer is unusable ("I prepared a draft for you. Review it below. Nothing
was sent or paid."). Everything else ends as in section 16.

**Deletion and suspension.** An AI draft is an ordinary draft: the customer's account deletion
cancels it (`customer_deleted`), a business or owner deletion cancels it (`business_deleted`), a
suspended business refuses the submit (`BUSINESS_UNAVAILABLE`) and the draft expires on its timer.

**Before the flag goes on.** Not run against a real model: the four schemas and the loop have
only met a fake. One staging turn that drafts an order and one that drafts a reservation are
required, and the injection fixtures should be run through the real model (ai-prompt-safety.md
section 8).

**Not done.** A draft cannot be edited (cancel it and ask again, or order from the business
page). The model cannot cancel its own earlier draft, so repeated changes can meet the open
orders cap until drafts expire. The fixed sentences are English only. No AI marker column: an AI
draft is told apart only by its `ai:` idempotency key. Opening hours are not checked for a
reservation proposal (nor by the reservation API today).
Tests: `tests/Feature/GochaAiOrderingTest.php`, three cases in `CommerceConcurrencyTest`,
`__tests__/aiOrdering.test.ts`.
