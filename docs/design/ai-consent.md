# AI consent (4-02)

One class decides AI consent: `App\Services\Ai\Pipeline\AiConsent`. Nothing else reads the
user's AI switch or consent version, and no class may hold the OpenAI client without asking it
(`tests/Unit/AiConsentArchitectureTest.php`).

**Status: built, partial.** The code, the versions, the re-ask and the withdrawal are done. The
always-on wording (consent version 2) is a **draft that needs lawyer review** and is not shown to
anyone: the server asks for version 1 until the owner sets `GOCHA_AI_CONSENT_REQUIRED_VERSION=2`.

## 1. The three questions

Every decision names a feature.

| Method | Question | Used for |
|---|---|---|
| `canProcessContentOf(sender, feature)` | May this person's content be put in a prompt? | Each message, voice note or file before it is sent to the model |
| `canShowOutputTo(viewer, feature)` | May this person be shown what the model wrote? | Catch Up response, translations, transcripts |
| `canTrigger(user, feature)` | May this person start the feature for themselves? (both of the above) | Gocha AI chat, `AiGate::run`, AI business drafts |

Helpers on the same class: `canProcessMessage(message, feature)` and
`filterMessages(messages, feature)` (decided by the sender), `messageMayStartWork(message)` (the
pipeline hook: the sender agreed to any scope), `stillAllows(userId, feature, lock)` and
`stillAllowsContentOf(userIds, feature, lock)` (read the people again from the database, for the
moment just before a result is stored; with `lock`, inside a transaction, their user rows stay
locked until the result is written, so a withdrawal saved meanwhile waits and its purge then
deletes the result).

The answer is always: the switch is on **and** the consent version the person agreed to is at
least the version the feature needs.

## 2. Where each AI path asks

| Path | Class that holds the client | Rule |
|---|---|---|
| Catch Up (sweep and pipeline) | `CatchUpBriefGenerator` | Reader: `canTrigger`. Each message: `filterMessages` (sender). Voice-note transcripts (4-05): only when the sender `canProcessContentOf(transcription)` and the reader `canShowOutputTo(transcription)`. Nothing left after the filter: the reader's old brief of that chat is deleted (no call). Before the brief is stored, the reader **and every sender in the prompt** are asked again (`stillAllowsContentOf`, rows locked); if anyone withdrew during the call the answer is thrown away. `GET /api/catch-up`: `canShowOutputTo`. Pipeline: `AiGate` asks `canTrigger(user, feature)`; the hook asks `messageMayStartWork`. |
| Catch Up overall summary (4-05) | `CatchUpOverviewGenerator` | Reader: `canTrigger(catch_up_overview)`; its prompt is the reader's own briefs only. Before storing: `stillAllows` (row locked) and every source brief unchanged (rows locked). `GET /api/catch-up`: `canShowOutputTo(catch_up_overview)`, and the overview is shown only while every message of every brief it was written from is still visible and its sender still `canProcessMessage(catch_up)` (`CatchUpOverviewGenerator::current`, PR #118 review). Items at read time: each cited message's sender `canProcessMessage(catch_up)` now (`CatchUpItemVisibility`), also the open reasons sent to the overview prompt. |
| Message translation | `MessageTranslationService` | Viewer `canShowOutputTo` first (also for a translation already stored); sender `canProcessMessage` before a call **and before a stored translation is shown** (so it is hidden at once on withdrawal, before the purge). Before storing, the sender is asked again (`stillAllows`, user row locked) and the message row is read again under a row lock; only the new key is changed in that fresh row, never the metadata loaded at the start of the request. If the sender withdrew during the call nothing is stored and the reader gets the original. |
| Voice transcription (2-08) | `VoiceTranscriptionService` | Sender `canProcessContentOf` at queue, job start and again before the text is stored; viewer `canShowOutputTo` at read time; translations only for members who may see output. |
| Gocha AI chat | `GochaAiChatService` | `canTrigger` in the controller (403 `AI_CONSENT_REQUIRED`) and again in the service. The history is the user's own chat with the assistant. |
| AI business draft (3-05) | `BusinessDraftService` | `canTrigger(listing owner)`, read from the database at start, upload and every job stage. |
| Retrieval index (4-03, off) | `RetrievalIndexer` | Each message: `filterMessagesSentSinceAgreement` (sender, `retrieval_index`, version 2, and only messages sent at or after `contentCoveredSince`, the time they agreed; owner's interim decision, `filterMessages` when `gocha.ai_retrieval.index.index_before_consent` is on). The gate asks `canTrigger(sender)`. Before the vectors are stored the sender is asked again (`stillAllowsContentOf`, row locked) and their agreement time read again. |
| Retrieval search (4-03, off) | `RetrievalSearch` | Asker: `canTrigger(asker, retrieval_index)` before the question is sent. Keyword half: `whereSenderAllows` in SQL before its `LIMIT`. Every result, keyword or vector: `canProcessMessage` (its sender, now). The question's embedding goes through the gate as `assistant_chat`. |
| Website reader (3-04) | none | Makes no model call. It fetches the business's own public website; the text only reaches the model through the AI business draft above. |

**Business drafts: the owner's rule.** The website text and the menu files are the business
owner's own content and the draft goes back to the owner, so the owner is sender and viewer at
once: `canTrigger(owner)`. It is the *listing owner's* consent, whoever pressed the button. It
needs version 1 (it describes sending the owner's own files, not always-on reading of chats).

## 3. The architecture test

`AiConsentArchitectureTest` reads the source of `app/` and fails when:

1. `allowsAiProcessing(`, `ai_features_enabled` or the consent version columns appear outside
   `Models/User.php` and `AiConsent.php`;
2. a file names `MeteredOpenAiClient` and is not in the approved list `MODEL_CALLERS`, or an
   approved one no longer makes **each** `AiConsent` decision listed for it there (for example
   `CatchUpBriefGenerator` must call `canTrigger`, `filterMessages` and `stillAllowsContentOf`;
   deleting `filterMessages` fails the test);
3. anything but the client mentions OpenAI's host (`openai.com`), the key's env names
   (`OPENAI_API_KEY`, `OPEN_AI_API_KEY`, any `env('OPENAI…')`), the key or base URL config, the whole
   `gocha.openai` array (it holds the key) or `services.openai`. `gocha.openai.model` and the
   timeouts may be read anywhere.

Adding an AI feature therefore means: ask `AiConsent` in the class that talks to the client, then
add the class to `MODEL_CALLERS` with the decisions it must make. That edit is the review point. It is a source check, not a
proof: it cannot see whether the right person is asked. `AiConsentTest` covers behaviour.

## 4. Versions

| Version | Wording | Covers |
|---|---|---|
| 1 | Shipped: "Message translation, Catch Up summaries and Gocha AI send the text of your messages to OpenAI" | `translation`, `catch_up`, `catch_up_overview` (4-05: Catch Up text again, written from the reader's own summaries), `assistant_chat`, `transcription`, `business_draft` |
| 2 | Always-on (**draft, needs lawyer review**) | Everything in 1, plus `retrieval_index`, `attention`, `suggested_replies` and any feature not listed |

- Stored on `users`: `ai_consent_version`, `ai_consent_version_agreed_at` (also the start of
  what the 4-03 index may use: `contentCoveredSince`),
  `ai_consent_reask_deferred_version` (migration `2026_12_25_000001`). Users with AI on were
  backfilled to version 1 with the time of their choice. A migration never raises a version.
- Config `gocha.ai.consent`: `required_version` (env `GOCHA_AI_CONSENT_REQUIRED_VERSION`,
  **default 1**), `latest_version` (2: the newest wording the build has copy for; the required
  version is capped at it), `feature_versions`, `default_version` (2: an unlisted feature fails
  closed), `purgers`.
- **Decision: old consent keeps working.** A user on version 1 keeps translation, Catch Up, Gocha
  AI, transcription and business drafts exactly as before, also after the required version is
  raised and after "Not now". Only the new always-on features need version 2. Catch Up through
  the event pipeline counts as version 1: same text, same provider, same purpose, and Catch Up
  already ran in the background every 5 minutes. If the lawyer decides otherwise, change
  `feature_versions`; no code changes.
- While the required version is 1 nobody can reach version 2, so the always-on features run for
  nobody. That is the safe state until the copy is approved.
- **What is recorded.** `POST /api/profile/ai-consent {enabled, version?}`: `version` is the
  wording the app showed. The server stores at most the required version. An app from before
  4-02 sends none and showed wording 1, so it records 1. A version is never lowered by a later tap.

## 5. Asking again

`/api/me` → `user.aiConsent`:

```json
{ "enabled": true, "version": 1, "agreedAt": "…", "requiredVersion": 2, "upToDate": false, "reask": true }
```

- `reask` is true when AI is on, the version is older than required and the user has not
  answered "Not now" for this required version.
- The app (`AiConsentReask`, mounted once in the main phase; web and native the same) shows a
  one-time sheet with **Agree** and **Not now**.
  - Agree: `POST /profile/ai-consent {enabled: true, version: requiredVersion}`.
  - Not now, the close button, the backdrop: `POST /profile/ai-consent/later`. Nothing they had
    changes. The sheet does not come back for this version. If that request fails the sheet still
    closes and returns on a later start.
  - After "Not now", Settings → AI shows a row "Gocha AI can do more" that opens the same sheet.
- The app shows the sheet (and the Settings row) only when `requiredVersion` is at most the newest
  wording it ships copy for (`AI_CONSENT_ALWAYS_ON_VERSION`, 2). A later server asking for a version
  this build cannot show would otherwise record the older version on Agree, keep `reask` true and
  bring the sheet back on every start.
- People who have AI **off** are not shown the sheet (they said no; asking again would be
  nagging). They see the current wording next to the switch in Settings and on the consent
  screen, and turning it on records the required version.
- `aiFeaturesEnabled` and `aiConsentDecided` are unchanged, so older app builds keep working.

## 6. Withdrawal

`AiConsent::withdraw()` (the Settings switch, `POST /profile/ai-consent {enabled:false}`):

1. **Stops at once.** The switch goes off and the version is cleared in the same save. Every
   question in section 1 then answers no. Jobs already queued carry ids only and ask again when
   they run: the pipeline job skips the person as reader and leaves their messages out of other
   prompts; the transcription job ends `unavailable`; the business draft stage fails `consent`.
   A call already in flight is caught before the result is stored: Catch Up briefs (reader and
   every sender in the prompt), translations (sender), transcripts (sender). Stored translations of
   their messages are hidden from every reader at once, before the purge removes them.
2. **Deletes derived data** in `App\Jobs\Ai\PurgeAiDerivedData` (user id and the withdrawal time,
   dispatched after the commit, 3 tries on a worker queue, no model call). It runs every class in
   `gocha.ai.consent.purgers`; each is safe to run twice:

| Purger | Deletes |
|---|---|
| `CatchUpBriefPurger` | **Every reader's** Catch Up briefs of every conversation the user is in or has written in (strict, owner decision after the PR #113 review), and the user's own briefs. Since 4-05 also the overall summaries of all those readers, whatever their age (they repeat those briefs); the readers are read from the brief rows before they are deleted, so a reader who left the chat is included (PR #118 review). Account deletion does the same for every chat the user is in or wrote in. No model call; they are written again on the next sweep without this person's messages |
| `TranscriptPurger` | Text and translations of the transcripts of their voice notes (rows become `unavailable`, chats are told) |
| `MessageTranslationPurger` | Stored translations of their messages (`messages.metadata.translations`); the message and its detected language stay. Each row is read fresh under a row lock and only `translations` is removed, so a write to another metadata key at the same time is kept |
| `BusinessDraftPurger` | AI business drafts and the uploaded menu files of their listings |
| `RetrievalEmbeddingPurger` (4-03) | The embeddings made from their messages, file names and voice transcripts (`ai_retrieval_chunks` by `sender_id`), and their messages waiting to be indexed: **all** of them while the person does not allow `retrieval_index` when the purge runs, only those made up to the withdrawal when they agreed again. Runs with the retrieval flag off too |

   - **Only what was made up to the withdrawal.** `withdraw()` locks the user row before it reads
     the withdrawal time, so a result stored meanwhile under that lock (the indexer, Catch Up,
     translations) is made no later than it. The job carries the time and each
     purger deletes only data made up to it (the retrieval purger: everything, while the person's
     AI is still off): transcripts queued, messages sent (their
     translations), briefs generated, drafts and uploads created. On a slow worker queue, or when
     the scheduled retry runs later, what was made after the person turned AI back on stays.
     A translation of an older message made after AI was turned back on cannot be told apart and
     goes too (it is made again on the next read).
   - **Durable until done.** The same save that turns AI off sets `users.ai_purge_pending_at`
     (migration `2026_12_25_000002`). Only a run in which every purger succeeded clears it (and only
     for that withdrawal or an earlier one). `gocha:ai-consent-purge-retry` runs every 5 minutes and
     runs the job inline again, with the same withdrawal time, for users whose marker is older than
     `gocha.ai.consent.purge_retry_after_minutes` (5), up to `purge_retry_batch` (50) per run. A
     failure leaves the marker for the next run.
   - **Sync queue (production today).** The job runs inside the "AI off" request. If a purger
     throws, the others still run, the failure is reported (`report()`) and the request still
     answers 200 with AI off, because the switch is already saved; the marker makes the scheduled
     retry finish the deletion. A dispatch that fails on a worker queue (queue down) is handled
     the same way.
   - **Embeddings (4-03).** `RetrievalEmbeddingPurger` is in the list
     (`docs/design/ai-retrieval.md` section 5). Before it runs the person's content is already
     not found: the search asks `canProcessMessage` for every result at query time.
   - Transcripts are deleted on every withdrawal, not only "on request" as the plan allows. This
     is the behaviour 2-08 shipped with and it is the stricter one.
   - Not deleted: `ai_usage_ledger` and `ai_budget_counters` (ids and money, no content).
3. **Summaries other people already have** that used this person's messages are **deleted**, for
   every reader of every conversation the person is in (strict option, owner decision). Nothing is
   rewritten by a model on someone else's action: a reader's brief comes back on the next sweep,
   built only from messages whose senders allow it. If nothing is left to summarize (for example
   the only other sender withdrew), the old brief is deleted and none is written. A brief whose
   model call was running when a sender in its prompt withdrew is thrown away. Lawyer to confirm
   the wording; the behaviour is the strict one.

## 7. Copy

- Version 1 wording is unchanged: `consent.aiBody`, `settings.aiHint`.
- Version 2 wording and the re-ask sheet are in `mobile/gocha-app/src/i18n/aiConsentStrings.ts`,
  in all 8 languages, marked **draft, needs lawyer review**. The translations were written with
  the English and have not been reviewed by a native speaker or a lawyer.
- The consent screen and Settings show the version 2 wording only when `requiredVersion` is 2.
- The draft says turning AI off "deletes the summaries, transcripts and other AI data made from
  your content". Since the PR #113 review that is what happens, including other readers' Catch Up
  briefs of the person's chats (section 6.3); before it, those briefs were kept and the copy
  promised more than the code did. Keep the two in step when either changes.

## 8. Turning the new wording on (owner)

1. The lawyer approves the English wording and each translation; the Privacy Policy names the
   new processing. Edit `aiConsentStrings.ts` to the approved text and ship that app build.
2. Wait until that build is what users have (older builds record version 1 and never show the
   sheet, which is safe).
3. Set `GOCHA_AI_CONSENT_REQUIRED_VERSION=2`, `php artisan config:cache`.
4. Users with AI on are asked once. Always-on features (4-03 onward) run only for those who agree.

A later change of scope is version 3: add copy, raise `latest_version`, list the features that
need it, raise the required version.

## 9. Open decisions

- Lawyer: the version 2 wording and its translations; the group rule (today: only consenting
  members' messages are read, so a summary of a mixed group can be incomplete); whether Catch Up
  through the event pipeline needs version 2; whether transcription and business drafts are
  covered by wording 1 (both are built but off). Decided by the owner (PR #113 review): on
  withdrawal, other readers' briefs of the person's conversations are deleted, not kept.
- Owner / client: whether people who declined AI should also be shown the sheet once; when to
  raise the required version.

## 10. Tests

`tests/Feature/AiConsentTest.php`: version matrix per feature; the gate and the prompt filter
apply the feature version; re-ask, "Not now" and agreeing later; what version is recorded; a
non-consenting sender is left out of translation, transcription, Catch Up (sweep and pipeline)
and the hook; a non-consenting viewer gets no brief, stored translation, transcript or Gocha AI
answer; withdrawal deletes derived data (every reader's briefs of the person's chats, not briefs
of other chats or other people's translations) and can run again; the deletion job is queued with
the id and withdrawal time only; a queued pipeline job does nothing for someone who withdrew; a
brief is not stored when the reader withdraws during the call.

After the PR #113 review: a stored translation is hidden once its sender turned AI off; a
translation in flight when the sender withdraws stores nothing and does not write back what the
purge removed; the translation purge keeps a metadata key written while it runs; a purge that fails
on the sync queue still answers 200 with AI off and the marker set, and the scheduled retry
finishes it and clears the marker (and is scheduled every 5 minutes); a brief with nothing left to
summarize is deleted without a model call; a brief is thrown away when a sender in its prompt
withdraws during the call; a late purge keeps what was made after AI was turned back on. The
MariaDB CI job runs `AiConsentTest` and the architecture test too (row locks, JSON text).
`tests/Unit/AiConsentArchitectureTest.php` (section 3). App: `__tests__/aiConsent.test.ts` (when the
sheet shows, which wording is recorded, no sheet for a wording newer than the build ships).
