# AI retrieval (4-03)

An index of consented chat content and a "find it" search over it ("the PDF Sara sent last
month"). Server only; the app screen is 4-08.

**Status: built, off, partial.** `GOCHA_AI_RETRIEVAL_ENABLED=false`. With the flag off nothing
here runs: no consumer is registered, no row is written, the endpoint answers 404. Even with it
on, nobody is indexed until the owner raises the required consent version to 2 (4-02). The
vector store choice is final only after the owner checks the production database version
(section 1); the code works on any answer.

Code: `app/Services/Ai/Retrieval/`, consumer
`app/Services/Ai/Pipeline/Consumers/RetrievalIndexConsumer.php`, purger
`app/Services/Ai/Consent/Purgers/RetrievalEmbeddingPurger.php`, command `gocha:ai-retrieval`,
config `gocha.ai_retrieval`, migration `2026_12_26_000001_create_ai_retrieval_tables.php`.

```
new message -> AiPipeline job (4-01) -> RetrievalIndexConsumer -> RetrievalIndexer
   sender consent (version 2, sent after agreeing) -> chunk -> AiGate::runEmbedding -> embeddingsFor -> VectorStore::replace

RetrievalSearch::search(asker, query, filters)
   asker consent -> memberships read NOW -> keyword half (messages table)
                                         -> vector half (AiGate::runEmbedding -> VectorStore::nearest)
   -> every hit loaded again from `messages` (deleted, hidden, blocked, sender consent) -> merge -> snippets
```

## 1. Owner: check the database version first

The plan says to choose the store by what the production database can do. The server could
not be reached while this was built, so the version is **not known**. Run one of these on the
server (`/var/www/html/gocha/app_gocha`); none of them changes anything:

```bash
# Works today, before this branch is deployed:
php artisan tinker --execute="echo DB::select('SELECT VERSION() AS v')[0]->v;"
# or, with the database user from .env:
mysql -u <DB_USERNAME> -p -e "SELECT VERSION();"

# After this branch is deployed (prints the version and the store that fits it):
php artisan gocha:ai-retrieval check
```

| `SELECT VERSION();` answers | Means | Do |
|---|---|---|
| `10.x.y-MariaDB…`, `11.0` to `11.6` (for example `10.11.6-MariaDB-0+deb12u1`) | MariaDB without vector functions | Keep `GOCHA_AI_RETRIEVAL_STORE=blob` (the default). Works as built. Moving to MariaDB 11.8 LTS later needs no data change here, but the database is shared with Rydit, so it is a server decision, not a Gocha one |
| `11.7.x-MariaDB…` or newer (`11.8` is the LTS) | MariaDB with `VEC_DISTANCE_COSINE` | Set `GOCHA_AI_RETRIEVAL_STORE=mariadb_vector`, `php artisan config:cache`. Same table, same rows, nothing to migrate |
| `5.5.5-10.11.6-MariaDB…` | MariaDB with the old replication prefix: read the number after `5.5.5-` | As the matching row above |
| `8.0.x`, `8.4.x`, `9.x` (no "MariaDB" in it) | Oracle MySQL. 9.x has a VECTOR type with other function names; not supported or tested here | `blob` |
| Anything else, or an error | Unknown | `blob`, and tell the developer the exact answer |

A wrong setting cannot break search: `mariadb_vector` on a server without the function falls
back to `blob` and logs `gocha.ai_retrieval.store_fallback` once an hour.

## 2. The spike: where the vectors live

**Recommendation: keep the embeddings in the app's own database, in one portable table, behind
a `VectorStore` interface with two implementations. Start on `blob`; switch to
`mariadb_vector` by config when the server has MariaDB 11.7+. No managed store.**

Why this works on an unknown version and upgrades cleanly: the embedding is stored as packed
little-endian float32 (`VectorMath::pack`, 4 bytes per dimension), which is exactly the binary
format of a MariaDB `VECTOR`. MariaDB 11.7+ vector functions read that BLOB column as it is
(checked on 11.8.10: `VEC_DISTANCE_COSINE(embedding, …)` on the blob column, and
`ALTER TABLE … MODIFY embedding VECTOR(512) NOT NULL` converts it in place). So the migration
never needs a VECTOR type, runs on MariaDB 10.11 and SQLite, and the upgrade is a config value.

### `VectorStore` (`app/Services/Ai/Retrieval/VectorStore.php`)

`replace(conversation, message, sender, source, hash, model, time, chunks)`,
`deleteForMessage(message, source?)`, `deleteForSender(sender, before?)`,
`nearest(vector, VectorQuery)`. `VectorQuery` always carries the conversation ids the asker is
in now; the store never decides access. Bound in `AppServiceProvider` through
`VectorStoreFactory::make()`.

| | `blob` (`BlobVectorStore`) | `mariadb_vector` (`MariaDbVectorStore`) | Managed store (not built) |
|---|---|---|---|
| Needs | Any database: MariaDB 10.11, SQLite (tests) | MariaDB 11.7+ | An account, a key, a network call per write, delete and search |
| How a search runs | An index-only query picks the ids of the newest `candidate_limit` (2000) chunks of the asker's conversations; their blobs are then read by primary key, 500 at a time, and PHP scores each exactly (cosine) | The database scores **every** chunk of the asker's conversations (`VEC_DISTANCE_COSINE`), `ORDER BY … LIMIT` | Their index, with our conversation ids as a metadata filter |
| Exact? | Yes, within the candidate set | Yes | Approximate |
| Data leaves the server | No | No | Yes: every vector, plus message and conversation ids |
| Extra schema | None | None | None here; their side |
| Tested | SQLite and MariaDB 10.11 (the CI job), all tests | Locally against MariaDB 11.8.10 in Docker (`test_the_mariadb_vector_store_agrees_with_the_blob_store`); **not in CI**, which has 10.11, so that test is skipped there |

**No vector index (HNSW), on purpose.** A vector index answers "the nearest rows in the whole
table" and applies `WHERE conversation_id IN (…)` afterwards. For a person in a few chats most
of those neighbours belong to other people and are thrown away, so matches are lost. An exact
scan of the asker's own chunks has no such problem and is fast enough at this scale (section
6). If one person's chunks ever outgrow it, the step is: `ALTER` the column to `VECTOR(n)`, add
`VECTOR INDEX`, and ask it for many more neighbours than needed before filtering; that is a
new `VectorStore`, nothing else changes.

### Managed store: looked at, not recommended

Examples: Pinecone, Qdrant Cloud, Upstash Vector, a hosted Postgres with pgvector. Nothing was
signed up for.

- **Cost.** Usage-priced; at this size (well under a million vectors) roughly a free tier to
  some tens of dollars a month. Prices were not checked for this task: read the provider's
  price page before any decision. The embedding calls cost the same either way.
- **Privacy.** A second company would hold a vector for every indexed message of every
  consenting user, with message and conversation ids. An embedding is not the text, but
  approximate text can be recovered from one, so it is personal data: a new sub-processor in
  the Privacy Policy, a data processing agreement, a region choice, and it must be named in
  the consent wording the lawyer is reviewing.
- **Deletion.** Withdrawal, delete-for-everyone and account deletion become remote calls that
  can fail; the 4-02 purge retry would have to cover them, and "deleted" would depend on
  someone else's system.
- **Access.** Membership would still be read here at query time and sent as a filter, and
  every hit still checked against `messages`, so it is no weaker, but it is one more place a
  mistake could leak.
- **When it would be right:** search across far more than one person's chats, or more than a
  few hundred thousand chunks per asker. Neither is planned.

A self-hosted engine (Qdrant, Postgres with pgvector) on the VPS avoids the privacy cost but
adds a service to a server shared with Rydit. Not worth it before the limits in section 6 are
near.

### Embedding model

`text-embedding-3-small` at **512 dimensions** (`gocha.ai_retrieval.embedding_model`,
`.dimensions`; the API's `dimensions` parameter shortens the vector). 2 KB per chunk instead of
6 KB at the full 1536, for a small loss of quality that has **not been measured on Gocha
data**. Price in the table (`gocha.ai_pipeline.prices`): 20 micro-dollars per 1000 tokens
($0.02 per million), a **start value to check against the provider's price page**; a model
missing from the table is charged at `default_price`, far too high rather than too low.
Vectors are stored at unit length. Each row records its model and dimensions, and a search
only reads rows that match the current setting, so changing either makes the old rows unused
until `gocha:ai-retrieval reindex` (they are not deleted automatically).

## 3. What is indexed

Tables (no VECTOR type, no chat text, no reader list):

- `ai_retrieval_chunks`: `conversation_id`, `message_id` (both cascade on delete),
  `sender_id`, `source`, `message_type`, `chunk_index`, `char_start`, `char_length`,
  `content_hash`, `model`, `dimensions`, `embedding` (blob), `message_created_at`. Index
  `ai_retrieval_chunks_candidates_index` (`conversation_id, model, dimensions,
  message_created_at, id, sender_id, source, message_type`) holds every column the blob
  store's candidate query filters or sorts on, so that query never reads a row (or a blob)
  it does not keep (PR #114 review, M1).
- `ai_retrieval_cursors`: per conversation, the last `messages.sequence` looked at.
- `ai_retrieval_dirty`: messages to look at again (`attempts`, `not_before`).

| Source | From | Notes |
|---|---|---|
| `body` | The text of a `text` message, a caption, the title of an offer, poll, RSVP or ride | Types `text`, `image`, `voice`, `file`, `offer`, `poll`, `rsvp`, `ride`. Not `emoji`, `call`, `order`, `reservation` |
| `file_name` | `metadata.fileName` of a `file` message | Not for images and voice notes (camera and recorder names say nothing) |
| `transcript` | The 2-08 transcript of a voice note, when one exists (`done`) | Decrypted in memory for the call; not copied anywhere |
| `document` | The extracted text of a shared document | **Not built.** Nothing in the app extracts text from chat files today, and a parser for user-uploaded PDFs and Office files is its own security task. The name is reserved; file names are indexed |

Rules, all in `RetrievalIndexer`:

- **Sender consent.** Only messages whose sender allows `retrieval_index`, which needs
  consent version 2. The gate asks again (`canTrigger(sender)`), and so does the store step,
  with the sender's row locked (`stillAllowsContentOf`), so a withdrawal during the call
  stores nothing. Chunks found for a sender who no longer allows it are deleted on sight.
- **Only what was sent after agreeing** (owner's interim decision, until the lawyer rules;
  section 5). A message is embedded only when `message.created_at >=` the time its sender
  agreed to their current consent version (`ai_consent_version_agreed_at`, which is at least
  version 2 for this feature): `AiConsent::filterMessagesSentSinceAgreement`. The store step
  reads that time again with the row locked (`contentCoveredSince`), so someone who turned AI
  off and on again during the call is not stored for what came before. The same rule applies
  to `reindex` (it only moves the cursor back; the walk uses the same code). Withdrawing
  clears the time, and agreeing again sets a new one, so what was sent while AI was off is
  never indexed. A later consent version 3 would move the time forward (stricter, never
  looser). Switch: `gocha.ai_retrieval.index.index_before_consent`
  (`GOCHA_AI_RETRIEVAL_INDEX_BEFORE_CONSENT`, default `false`); true goes back to indexing a
  consenting sender's whole `history_days`. Turned off again, the next look at such a message
  deletes its chunks.
- **The sender pays.** One embeddings call per sender and batch (up to 64 chunks), through
  `AiGate::runEmbedding` as feature `retrieval_index`: kill switch, consent, breaker, the four
  budgets, a ledger row with tier `embedding`. The estimate is the input's bytes at the
  model's price, an upper bound.
- **No text is stored.** A chunk is a vector and a character range. `content_hash` is an HMAC
  of the source text with the app key (it cannot be used to test guesses of a short message).
  The transcript stays encrypted in its own table.
- **No access list.** A row says whose content it is (`sender_id`, for the purge), never who
  may read it.
- **Chunks.** `TextChunker`: 800 characters with 100 shared, cut at a sentence end or a space;
  a chat message is nearly always one chunk. Texts under 12 characters ("ok") are not embedded;
  the keyword half still finds them. A source is cut at 20 000 characters.
- **Order of work.** Each job first takes up to 50 messages from the dirty list, then walks
  the conversation after its cursor in windows of `scan_messages` (200) **sequence numbers**,
  through the `(conversation_id, sequence)` index, so a window reads at most 200 rows however
  long the conversation is. The walk starts at the first message inside `history_days` (365),
  found with one row of the `(conversation_id, created_at)` index. A source whose hash is
  unchanged costs nothing, so running twice is safe. History is indexed lazily, a window with
  work per job, when a conversation next has activity. A window with nothing to embed
  (emoji, calls, people who did not agree, messages sent before agreeing) makes no call: the
  cursor moves past it and the job looks at the next one, up to `max_empty_windows` (10).
  Such a window is **not** progress: only a stored embedding queues a follow-up job
  (`AiPipelineRun::madeProgress`), so a long stretch of nothing never keeps the queue busy.
  The sequence is taken under the conversation row lock (`MessageSequencer`), so a message
  can never become visible behind the cursor; a message stored without one (mid-deploy) is
  numbered later, after it.
- **Refusals.** A global or feature budget, the breaker or the kill switch end the job and
  leave the cursor where it was. A person's own daily budget puts their messages on the dirty
  list until the next UTC day and the others go on; for the rest of that job their later
  messages get the same time without asking the gate again, also when the job then runs out
  of calls. "Try again soon" (no calls left) never brings a later time forward. A failed call
  puts the batch aside for 30 minutes (5 attempts) and ends the job.
- **Deleted for everyone:** `MessageDeletionService` removes the chunks in the same
  transaction (while the flag is on, and only once the tables exist: with the flag on before
  `migrate` the delete still succeeds and leaves the rows to the prune). The indexer also
  removes them when it meets a deleted message, `gocha:ai-retrieval prune` (daily) removes
  any left from a time the flag was off, and a hard delete cascades. The prune walks the
  chunk table in primary-key ranges of 1000 ids, joins each range to `messages` and deletes
  what it found by primary key, so no statement scans or locks the whole table.
- **`APP_KEY`.** `content_hash` is keyed with the app key. Rotating `APP_KEY` makes every
  stored hash differ from the text, so the search serves **no vector hits for indexed
  history** (the keyword half still works) until each conversation is indexed again:
  `php artisan gocha:ai-retrieval reindex --conversation=<id>` per conversation, at embedding
  cost. New messages are indexed with the new key as usual.
- **Changed after sending.** A transcript that arrives or is removed marks the message dirty
  (`ChatRealtime::messageUpdated`, reason `transcript`) and arms the pipeline. There is no
  "edit message" in the product today; when one is added it must call
  `RetrievalIndexer::markDirty()`. Until re-indexed, a changed source is never served: the
  search compares the hash.

The consumer is listed in `gocha.ai_pipeline.consumers` only while the flag is on (conversation
types `dm` and `group`), so with it off the pipeline queues and runs exactly what 4-01 did. It
has priority `normal`: dropped when the `ai` queue is behind, stopped at 90% of the global
budget, and it shares the job's 12 calls and 50 seconds with Catch Up, which runs first.

## 4. Search

`RetrievalSearch::search(User $asker, string $query, array $filters)` returns
`{mode, results[]}`. Filters: `conversationId`, `senderUserId`, `from`, `to`, `types`, `limit`
(10, at most 25).

**The access rule, applied on every call:**

1. **Asker consent**: `canTrigger(asker, retrieval_index)` (version 2). Otherwise `mode:
   consent`, no results, nothing sent.
2. **Membership now**: `currentConversationIds()` reads the asker's conversations from the
   database (`Conversation::listedFor`, the chat-list rule) for this one search. Both halves
   are limited to them. A person who left a chat finds nothing from it, also not their own old
   messages, and no index row had to change. Chats the asker hid or locked are left out.
3. **Every hit is loaded again from `messages`** inside those conversations and dropped when
   it is deleted for everyone, deleted by the asker for themselves (`message_hides`), or from
   a person blocked in either direction (`UserBlock::hiddenUserIdsFor`): the Catch Up rule.
4. **Sender consent now**: a result whose sender does not allow `retrieval_index` at this
   moment is dropped, in both halves, so a result is always safe to pass to a model (4-08) and
   a withdrawal hides content before its purge has run. The keyword half applies it in SQL
   too (`AiConsent::whereSenderAllows`), before its `LIMIT`.

**Hybrid.**

- *Keyword half*: the question's words (up to 8, two characters or more), `LIKE` on
  `messages.body` and on file names, newest 200 matches by `created_at` (then id), ordered by
  how many words match, then newest. It needs no index row and no model call. Senders without
  consent are left out in SQL, before the `LIMIT`, so they cannot use it up. On MariaDB the
  query names `messages_conversation_id_created_at_index` (`FORCE INDEX`): it reads the
  asker's conversations through that index. Without it MariaDB can walk the primary key
  backwards over the whole table (the old `ORDER BY id DESC`, 1.3 to 2.1 s on 2 million
  rows), or start from `users` (the consent subquery) and read every message of every
  consenting person. When the checks after SQL leave fewer than `limit` results, the next
  older 200 are read, up to `keyword_pages` (3) pages.
- *Vector half*: the question is embedded through `AiGate::runEmbedding` as feature
  `assistant_chat` (interactive; the asker's budget), then `VectorStore::nearest` for
  `limit * 4` neighbours. Hits under 0.25 cosine similarity are dropped. A `types` filter is
  passed to the store (`VectorQuery::types`, and the sources those types can have), so its
  candidate set holds only chunks that can be results. When the checks against `messages`
  (deleted, hidden, blocked, consent, changed source) leave fewer than `limit` and the store
  had more above the floor, it is asked again for four times as many, up to `limit * 50`
  (at most 500). It finds transcripts (encrypted at rest, so `LIKE` cannot) and wording that
  differs from the question.
- *Merge*: reciprocal rank fusion, `1 / (60 + rank)` per list, summed; a message in both lists
  rises. One result per message.
- *When the vector half cannot run* (budget, breaker, pipeline flag off, a failed call):
  `mode: keyword`, keyword results only. Never an error for that.

A result: `messageId`, `conversationId`, `sequence` (to jump to it), `senderUserId`, `type`,
`source`, `snippet` (up to 200 characters, cut from the message now), `sentAt`, `matched`
(`keyword`, `semantic`), `score`.

**Endpoint** (internal, for 4-08): `POST /api/ai/retrieval/search`, `auth:sanctum`,
`throttle:20,1`, 404 while the flag is off, 403 `AI_CONSENT_REQUIRED` without consent. POST so
the question is not in a URL or access log. No app code calls it.

**FULLTEXT was not used.** It does not exist on SQLite (tests), InnoDB's default ignores words
under three characters, MariaDB has no built-in tokenizer for languages written without
spaces, and adding the index rebuilds `messages`. `LIKE` inside one person's conversations is
bounded by their own message count.

## 5. Withdrawal and deletion

- `RetrievalEmbeddingPurger` is in `gocha.ai.consent.purgers`. It deletes the chunks with the
  person's `sender_id`, and their messages on the dirty list:
  - when the person does **not** allow `retrieval_index` when the purge runs (the usual case:
    AI is still off), **all** of them, whatever the withdrawal time says;
  - when they allow it again (they turned AI back on before a late purge ran), only rows made
    up to the withdrawal time (`created_at <= before`), so what was indexed since stays.

  Safe to run twice; runs with the retrieval flag off; a no-op before the migration ran.
  Why: `AiConsent::withdraw` used to take the withdrawal time before its save waited for the
  user row lock that the indexer's store step holds, so a chunk stored in that wait could be
  made in the next second and escape `created_at <= before` (PR #114 review, M3). Now
  `withdraw` locks the user row first and reads the time after, and the purger ignores the
  time for anyone whose AI is still off.
- Before the purge runs, their content is already not found (section 4, rule 4) and not
  indexed (section 3).
- **Earlier messages: not indexed (owner's interim decision, until the lawyer rules).** Only
  messages sent after the sender agreed to version 2 are embedded (section 3), also on a first
  index of an old conversation and on `reindex`. Turning AI back on does not bring old content
  back: what was sent before agreeing again is not indexed. If the lawyer approves a backfill
  **and** the version 2 wording says so, set `GOCHA_AI_RETRIEVAL_INDEX_BEFORE_CONSENT=true`,
  `config:cache`, and run `php artisan gocha:ai-retrieval reindex --conversation=<id>` for the
  conversations to backfill (unchanged sources cost nothing).
- Messages sent before agreeing are still found by the **keyword** half (it reads
  `messages`, needs no index row and makes no model call), when the sender allows retrieval
  now. Whether that should also stop at the agreement time is part of the same lawyer
  question (section 9).

## 6. Scale limits (honest)

Measured on a developer Mac with the database in Docker, 512 dimensions, random vectors. The
VPS is shared and slower; treat these as the right order of size, not a promise.

| Store | Chunks scored | One search |
|---|---|---|
| `blob` (PHP) | 500 | about 45 ms |
| `blob` | 2 000 (the default limit) | about 180 ms (145 ms after the M1 fix, below) |
| `blob` | 10 000 | about 900 ms |
| `mariadb_vector` | 1 250 | about 11 ms |
| `mariadb_vector` | 12 500 | about 130 ms |
| `mariadb_vector` | 160 000 | about 900 ms |

- **`blob` scores only the newest 2000 chunks of the asker's conversations.** Someone with
  more indexed content gets vector matches from recent messages only; older ones are found by
  the keyword half, or by giving `from`/`to` or `conversationId`, which moves the window.
  2000 chunks is roughly 2000 messages. Raising `candidate_limit` costs about 90 ms per 1000.
- **`mariadb_vector` scores everything the asker can see.** Comfortable to about 50 000
  chunks per asker; past a few hundred thousand it needs the vector index step from section 2.
- **Storage:** about 2.2 KB per chunk at 512 dimensions, so 100 000 chunks is about 220 MB and
  a million about 2.2 GB in the app database, on a disk shared with Rydit. Watch
  `/admin/ai` ("Retrieval index").
- **Keyword half:** `LIKE '%word%'` reads the asker's own messages (index `conversation_id,
  created_at`, forced on MariaDB), not the table. Slow only for someone in very large groups.
- **Measured after the PR #114 review** (MariaDB 10.11.20 in Docker on a developer Mac,
  2 million messages, the asker in 3 conversations holding the oldest 60 000 of them, 198 572
  chunks of which 60 000 are the asker's, 2 KB blobs):

  | Query | Before | After |
  |---|---|---|
  | Keyword half | 1.34 to 1.44 s: `PRIMARY` walked backwards (`ORDER BY id DESC`) | 0.15 to 0.16 s: range on `messages_conversation_id_created_at_index`, consent by `users` primary key |
  | Blob candidates | 0.33 to 0.35 s: every one of the 60 000 rows (with its blob) read and sorted | 0.044 to 0.047 s: ids from `ai_retrieval_chunks_candidates_index` alone ("Using index"); the whole `nearest()` with the 4 primary-key loads and scoring 2000 chunks: 0.14 to 0.15 s |

  `tests/Feature/AiRetrievalQueryPlanTest.php` (MariaDB CI job) EXPLAINs these queries on a
  smaller table and fails on a whole-table plan.
- **Indexing throughput:** one `ai` worker, 12 calls per job shared with Catch Up, up to 64
  chunks per call. Backfilling a long history takes many jobs and is first to be shed.
- **Cost:** embeddings are cheap next to chat calls. At $0.02 per million tokens, a million
  average chat messages (about 20 tokens each) is about $0.40; a search is one call of a few
  tokens, charged 1 micro-dollar at least. `retrieval_index` has its own daily budget
  ($1, `GOCHA_AI_BUDGET_RETRIEVAL_DAILY_MICROS`, a start value).
- **Quality is unmeasured.** No evaluation set exists yet: the 0.25 similarity floor, 512
  dimensions, the chunk size and the merge are reasoned defaults. 4-08 should bring a small
  labelled set before release.
- The indexer embeds a message's own text only, without the surrounding conversation, so
  "the PDF Sara sent last month" depends on the `senderUserId` and date filters that 4-08
  derives from the question, not on the vector knowing who Sara is.

## 7. Admin and logs

`/admin/ai` gains one line, "Retrieval index": on or off, store, model, chunks,
conversations, messages waiting, and today's embeddings calls, tokens and cost (ledger rows
with tier `embedding`). Indexing shows in the usage table under `retrieval_index`, search
questions under `assistant_chat`.

Logs (ids and counts only): `gocha.ai_retrieval.embed_failed`,
`gocha.ai_retrieval.query_embed_failed`, `gocha.ai_retrieval.store_fallback`, plus the gate's
`gocha.ai_pipeline.call` and `.refused`.

`php artisan gocha:ai-retrieval check | status | prune | reindex --conversation=<id>`. None
calls a model.

## 8. Turning it on (owner)

1. The 4-01 steps (`docs/design/ai-pipeline.md` section 13): queue worker, `gocha-ai`,
   budgets, price table **including the embedding model**, `GOCHA_AI_PIPELINE_ENABLED=true`.
2. The 4-02 steps (`docs/design/ai-consent.md` section 8): lawyer-approved version 2 wording,
   which must cover "an index of your messages, file names and voice transcripts is kept so
   you and the people in your chats can find them", then
   `GOCHA_AI_CONSENT_REQUIRED_VERSION=2`.
3. `php artisan migrate`, `php artisan gocha:ai-retrieval check`, set
   `GOCHA_AI_RETRIEVAL_STORE` as it recommends.
4. `GOCHA_AI_RETRIEVAL_ENABLED=true`, `php artisan config:cache`, `queue:restart`. Staging
   first, with an OpenAI key the owner agreed to use there.
5. Off again: set the flag to false and `config:cache`. Rows stay (the purge and the prune
   still work); delete them with `TRUNCATE ai_retrieval_chunks` if the feature is dropped.

## 9. Open decisions

- **Owner:** the database version (section 1) and with it the store; the embedding model,
  dimensions and its price entry; the `retrieval_index` daily budget and its 90% ceiling of the
  global budget; whether hidden and locked chats should stay out of search.
- **Lawyer:** that the version 2 wording covers the index; whether messages sent before a
  person agreed may be indexed (section 5; interim owner decision: no, switch
  `index_before_consent`), and whether the keyword half should stop at the agreement time too; whether keyword-only results should also require
  the sender's consent (today they do, the strict choice).
- **4-08:** the screen, turning a question into filters, an evaluation set.

## 10. Not in 4-03

- No app UI and no change to `GochaAiChatService` (4-08).
- No text extraction from shared documents (section 3).
- No vector index and no managed store (section 2).
- The existing `GET /api/search` is unchanged here. Its message search returned messages
  deleted for everyone and ignored `message_hides` (found while reading it for 4-03); that was
  fixed separately on phase/3 (PR #115, `GlobalSearchTest`).

## 11. Tests

`tests/Feature/AiRetrievalTest.php` (OpenAI faked with deterministic bag-of-words vectors): flag
off and pipeline off index nothing and the endpoint is 404; the shipped config registers no
consumer; only version 2 senders are indexed and nothing of the others is sent; nobody is
indexed while the required version is 1; an asker without consent gets nothing and their
question is not sent; a sender who turned AI off is not found before the purge ran, and is not
stored when they withdraw during the call; only messages sent after the sender agreed are
indexed, also on reindex, the `index_before_consent` switch backfills and turning it off again
removes what it made, and someone who agreed again during the call is not stored for what came
before; **a person who left a conversation finds nothing
from it**; the store only returns rows of the conversations it was given; hidden and locked
chats; deleted, hidden-for-me and blocked content; a deleted message whose chunk was left
behind; the prune walks every id range; delete-for-everyone with the flag on before the tables
exist (SQLite only); the withdrawal purge through the real switch, and the `before` time; the
purge removes every chunk of a person whose AI is still off, also one made after the withdrawal
time; a spent feature
budget sends nothing and leaves the cursor; a person's spent daily budget puts their messages
aside while others go on, and keeps their next-day time when the job then runs out of calls;
"try again soon" never brings a later time forward; the breaker; the question's ledger row and the keyword fallback; a
chat reservation cannot pay for embeddings or the reverse; indexing twice makes no second call
and the row holds no text; transcripts and file names, a changed and a removed transcript;
result shape and filters; keyword matches of senders without consent do not use up the limit,
and matches dropped after SQL are refilled from older pages; hidden vector hits do not starve the
result; a type filter applies before the store's candidate limit; the history walk by sequence,
a window with nothing to embed queues no follow-up, a window with work does; auth and throttle; the chunker; packing and store choice; and, on
MariaDB 11.7+ only, the native store against the PHP scorer. The MariaDB 10.11 CI job runs the
file too (the migration and the blob store on the real engine), and
`tests/Feature/AiRetrievalQueryPlanTest.php` (skipped on SQLite): about 30 000 messages and 6 000
chunks, the real queries captured while they run and EXPLAINed. The keyword half must read
`messages` first through `messages_conversation_id_created_at_index` (range) with `users` by
primary key; the vector hits load must start from `messages` on a range; the blob candidate
query must use `ai_retrieval_chunks_candidates_index` as a covering index ("Using index"), with
and without every filter, and the blobs must be read by `PRIMARY`. Checked locally on MariaDB
10.11.20 and 11.8.10. At that size the old `ORDER BY id DESC` query still gets a range plan
(the backwards primary-key walk needs a table near the 2 million rows measured in section 6),
so the test catches it through the forced index and the `users` row, not the original plan
itself.
