# Voice-note transcription (2-08)

Built, **off by default** (`GOCHA_TRANSCRIPTION_ENABLED=false`). Code:
`App\Services\Chat\VoiceTranscriptionService`, jobs `App\Jobs\Chat\TranscribeVoiceMessage`
and `TranslateVoiceTranscript`, table `message_transcripts`, client
`src/chat/voiceTranscript.ts` + `components/chat/VoiceTranscriptView.tsx`.

## 1. Flow

1. `POST /conversations/{id}/messages` with `type=voice` stores the note as before
   (`ChatMediaMessageService::createVoice`, private disk, m4a).
2. The controller calls `VoiceTranscriptionService::queue`. If every gate passes it writes
   a `pending` row and dispatches `TranscribeVoiceMessage($messageId)` **after commit**.
3. The job reads the file from the private disk (`PrivateMedia::resolve`, never a URL),
   sends it to OpenAI through `MeteredOpenAiClient::transcribe`, stores text + language,
   sets `done`, and broadcasts `message.updated` with `reason: transcript`
   (`ChatRealtime::messageUpdated`, built per viewer).
4. For each app language of the audience that differs from the transcript language
   (consenting, not blocked, max 4) it queues `TranslateVoiceTranscript($id, $lang)`,
   which calls the existing `MessageTranslationService` and broadcasts again.

OpenAI is never called inside a request. As with push, a `sync` queue outside
`local`/`testing` skips transcription (one warning per hour); no row is written.

## 2. Gating

| Gate | Where | Effect |
|---|---|---|
| Kill switch off | `queue`, and again in the job | Not queued; a pending row ends `unavailable` (`disabled`) |
| Sender has not allowed AI (`allowsAiProcessing()`) | `queue`, job, payload | Not queued; later withdrawal hides the text from everyone |
| Viewer has not allowed AI | payload | `transcript.status = unavailable`, no text |
| Broadcast list | `queue` | Not transcribed (each copy is a separate message; v1 limit) |
| Hourly budget (`gocha.transcription.hourly_budget`, 120) | client | `unavailable` (`budget`), alert mail once per hour |
| Open shared OpenAI circuit | client | `unavailable` (`budget`) |
| Per-sender daily cap (`daily_seconds_per_user`, 3600 s of audio) | job | `unavailable` (`daily_cap`) |
| OpenAI error, missing file, > 25 MB, empty text | job | `failed` |

**Rule:** a viewer sees transcript text only while **both** the viewer and the sender
allow AI processing. That holds for the sender viewing their own note too.

## 3. Model and budget

- Model: `GOCHA_TRANSCRIPTION_MODEL`, default `gpt-transcribe`. Source:
  https://developers.openai.com/api/docs/guides/speech-to-text (read 2026-12-11):
  `gpt-transcribe` is the recommended model, returns `text` and `languages[{code}]`;
  `whisper-1`, `gpt-4o-transcribe` and `gpt-4o-mini-transcribe` are deprecated
  (shutdown 2027-02-26). Limit 25 MB; m4a, webm and ogg are accepted.
- `MeteredOpenAiClient::transcribe` has its **own** hourly key
  (`openai:transcribe:calls:YmdH`), separate from the chat budget, and reaching it does
  not open the shared circuit. One HTTP attempt, 60 s timeout; job timeout 85 s, below
  the queue's `retry_after` of 90 s, `tries = 1`, so a note is never paid for twice.
- Translations go through `chatJson` and count against the normal chat budget.

## 4. Payload

Voice messages get an additive `transcript` (null when never queued):

```json
{"status": "pending|done|failed|unavailable", "text": "...", "originalText": "...",
 "isTranslated": true, "language": "en"}
```

`text` is the viewer's language when a translation exists, else the original. Payloads
read stored data only (no OpenAI call while listing). Old apps ignore the field.

## 5. Privacy

- Stored in `message_transcripts`, not in `messages.body`/`metadata`, so push previews,
  chat list previews, Catch Up and broadcast copies cannot pick it up. Push for a voice
  note still says "Voice message"; hidden/locked chats keep the generic push.
- `text` and `translations` use Laravel's `encrypted` cast.
- Jobs carry ids (and a language code) only, so the queue and `failed_jobs` never hold
  audio or text. Logs carry message id, status and a short reason code or exception
  class name, never text or audio.
- Delete for everyone deletes the row; the message FK cascades it when the message or
  the sender's account is deleted. Delete for me keeps it for the others.
- A job that finishes after a delete only updates, never inserts, so nothing comes back.

## 6. Client

Under the voice player (`MessageBubble`, shared by native and web): "Transcribing…"
while pending, then a collapsed "Show transcript" / "Hide transcript" with the text, and
"Show original" / "Show translation" when translated. Failed and unavailable show
nothing. Strings in all 8 dictionaries.

## 7. Turning it on

Queue worker running (`QUEUE_CONNECTION=redis`), `OPENAI_API_KEY` set, privacy policy
names OpenAI for voice transcription (store sheets in `mobile/gocha-app/store/privacy/`),
then `GOCHA_TRANSCRIPTION_ENABLED=true` and `php artisan config:cache`.

## 8. Limits

Accuracy varies with language and noise. A viewer who changes app language after the
note was transcribed sees the original until a later note. Notes sent before the switch
was turned on are not transcribed. Not run against the real OpenAI API.
