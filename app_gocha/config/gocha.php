<?php

return [
    'planned_hostname' => env('GOCHA_PLANNED_HOSTNAME', 'app.gocha.ai'),

    // Where the apps open the realtime socket (docs/design/realtime.md). Published in
    // GET /api/meta. With no REVERB_CLIENT_HOST the apps keep realtime off and poll.
    'realtime' => [
        'client_host' => env('REVERB_CLIENT_HOST'),
        'client_port' => (int) env('REVERB_CLIENT_PORT', 443),
        'client_scheme' => env('REVERB_CLIENT_SCHEME', 'https'),
        // nginx serves the socket under /ws. Empty when the app talks to Reverb directly.
        'client_path' => env('REVERB_CLIENT_PATH', '/ws'),
    ],

    'auth' => [
        'closed_membership' => env('GOCHA_CLOSED_MEMBERSHIP', false),
        'otp_length' => 6,
        'otp_ttl_minutes' => 10,
        'otp_max_attempts' => 5,
        'otp_resend_cooldown_seconds' => 60,
        'otp_request_per_email_per_minute' => 10,
        'otp_request_per_ip_per_minute' => 40,
        'otp_request_message' => 'If your email is registered, a code has been sent.',
        'otp_signin_request_message' => 'A sign-in code has been sent to your email.',
        'otp_signup_request_message' => 'A verification code has been sent to your email.',
        'sms_per_phone_per_day' => 8,

        // Switching to another account needs that account's own device token;
        // being linked is not enough. False restores the link-only switch.
        'switch_requires_device_token' => env('GOCHA_SWITCH_REQUIRES_DEVICE_TOKEN', true),

        // Device token lifecycle, see docs/design/auth-tokens.md. Expiry and
        // rotation only apply to tokens issued to (or rotated by) clients that
        // send X-Gocha-Token-Rotation. Shipped builds and web keep tokens that
        // never expire.
        'device_tokens' => [
            // False stops the rotation hint and POST /auth/token/rotate.
            // Expiring tokens keep sliding, so nobody is signed out.
            'rotation_enabled' => env('GOCHA_TOKEN_ROTATION_ENABLED', true),
            'idle_days' => 180,
            'rotate_after_days' => 14,
            'grace_minutes' => 10,
            'legacy_prune_days' => 365,
            'rotate_per_minute' => 12,
            'issue_per_minute' => 20,
        ],
    ],

    // App Store guideline 1.2: user content safety. Terms are masked in
    // messages and statuses; reports email the alerts address.
    'moderation' => [
        'blocked_terms' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'GOCHA_MODERATION_BLOCKED_TERMS',
                // Unambiguous English terms only: words like "retard" (French),
                // "fag" or "pussy" (cat) have innocent meanings and are left out.
                'fuck*,motherfuck*,shit,shits,shitty,bullshit,cunt*,bitch*,asshole*,'
                .'nigger*,nigga*,faggot*,slut*,whore*,dickhead*,kike*',
            )),
        ))),
    ],

    'review_login' => [
        'email' => env('GOCHA_REVIEW_LOGIN_EMAIL'),
        'password' => env('GOCHA_REVIEW_LOGIN_PASSWORD'),
        'name' => env('GOCHA_REVIEW_LOGIN_NAME', 'Google Review'),
    ],

    'firebase' => [
        'web_api_key' => env('FIREBASE_WEB_API_KEY'),
        'project_id' => env('FIREBASE_PROJECT_ID'),
        'auth_domain' => env('FIREBASE_AUTH_DOMAIN'),
        'app_id' => env('FIREBASE_APP_ID'),
        'connect_timeout' => 5,
        'timeout' => 12,
    ],

    // Push notifications (docs/design/push.md). Off until the app can receive them.
    'push' => [
        // Kill switch: false queues and sends nothing.
        'enabled' => env('GOCHA_PUSH_ENABLED', false),
        // fcm | log | null. fcm is only honoured when APP_ENV is production and
        // APP_URL is on the host below, so staging (a copy of real user data)
        // can never push, even with a copied .env.
        'driver' => env('GOCHA_PUSH_DRIVER', 'null'),
        'production_host' => env('GOCHA_PUSH_PRODUCTION_HOST', 'app.gocha.ai'),
        // Path to the Firebase service-account JSON file, or the file base64-encoded.
        'service_account_json' => env('FIREBASE_SERVICE_ACCOUNT_JSON'),
        // One chat is pushed to one account at most once in this many seconds.
        'collapse_seconds' => 5,
        'connect_timeout' => 5,
        'timeout' => 10,
        'concurrency' => 25,
    ],

    // Chat with a business (3-02). Only a new business conversation counts;
    // reopening an existing one is free.
    'business_chat' => [
        'new_per_hour' => (int) env('GOCHA_BUSINESS_CHAT_NEW_PER_HOUR', 10),
        'new_per_day' => (int) env('GOCHA_BUSINESS_CHAT_NEW_PER_DAY', 30),
    ],

    // Voice and video calls (docs/design/calls-backend.md). Off until the call client ships.
    'calls' => [
        // Kill switch: false makes every call endpoint answer 404 CALLS_DISABLED, except
        // leave and the webhook, and the sweep closes every live call (reason `disabled`).
        'enabled' => env('GOCHA_CALLS_ENABLED', false),
        // livekit | null. null: signalling works, there is no media and no token.
        'provider' => env('GOCHA_CALLS_PROVIDER', 'null'),
        'livekit' => [
            // wss://<project>.livekit.cloud, handed to the apps with each join token.
            'url' => env('LIVEKIT_URL'),
            'api_key' => env('LIVEKIT_API_KEY'),
            'api_secret' => env('LIVEKIT_API_SECRET'),
        ],
        // End-to-end media encryption for new calls (1B-07). Off until the owner turns it on
        // after real-device tests. On: a build that does not send `X-Gocha-Call-E2EE: 1`
        // cannot start or answer a call (426 CALL_UPDATE_REQUIRED).
        'e2ee' => env('GOCHA_CALLS_E2EE', false),
        // An unanswered call stops ringing and is recorded as missed.
        'ring_timeout_seconds' => 45,
        // How long a join token may be used to enter the room. Not the call length.
        // Short, so a token handed out just before a call ends is soon useless.
        // A client that drops asks POST /calls/{id}/token for a new one.
        'join_token_ttl_seconds' => 60,
        // A participant whose connection dropped has this long to join again
        // before they leave the call (a reconnect is a leave and a join).
        'reconnect_grace_seconds' => 15,
        // A call still open after this long is closed by gocha:calls-sweep.
        'max_call_minutes' => 720,
        // With the null provider there is no media and no webhook, so nobody can
        // still be in a call this long after it started: the sweep closes it.
        'max_call_minutes_without_provider' => 240,
        // The caller plus the members who are rung, and again on each join.
        // 8 from the 1B-10 load test (docs/design/calls-load.md, Q6); raise only
        // after a real-device group call stays good.
        'max_group_participants' => 8,
        // gocha:calls-sweep asks the provider who is in the room of each call
        // answered this long ago, to catch up with webhooks it dropped. At most
        // this many calls a run.
        'reconcile_after_seconds' => 120,
        'reconcile_per_run' => 100,
        'start_per_minute' => 10,
        'signal_per_minute' => 120,
        'read_per_minute' => 120,
        // Per address. The signature is the real gate; a low limit would drop
        // events that end calls.
        'webhook_per_minute' => 6000,
    ],

    'resend' => [
        'api_key' => env('RESEND_API_KEY'),
        'from' => env('RESEND_FROM', 'Gocha <noreply@gocha.ai>'),
        'from_name' => env('RESEND_FROM_NAME', 'Gocha'),
    ],

    'google_places_api_key' => env('GOOGLE_PLACES_API_KEY'),

    'openai' => [
        // Infisical stores this as OPEN_AI_API_KEY; accept either name.
        'api_key' => env('OPENAI_API_KEY', env('OPEN_AI_API_KEY')),
        'model' => env('OPENAI_CATCH_UP_MODEL', 'gpt-4o-mini'),
        'base_url' => 'https://api.openai.com/v1',
        'connect_timeout' => 5,
        'timeout' => 20,
        'max_tokens' => 400,
        'hourly_baseline' => 40,
        'hourly_budget' => 80,
    ],

    // Chat media, offer images and verification documents (1A-16): stored on the
    // private disk and served only through signed URLs. See App\Services\Media\PrivateMedia
    // and docs/ops/private-media.md.
    'private_media' => [
        'disk' => 'private',
        // Read-only fallback for files not yet copied by gocha:media-make-private.
        'legacy_disk' => 'public',
        // A signed URL works for this long (rounded up to the next bucket).
        'url_ttl_minutes' => (int) env('GOCHA_MEDIA_URL_TTL_MINUTES', 360),
        // URLs signed within one bucket are identical, so caches keyed by URL keep working.
        'url_bucket_minutes' => 60,
    ],

    // Chat images, voice notes and files. Read only through ChatMediaStorage.
    'chat_media' => [
        // Upload limits in kilobytes. PHP's upload_max_filesize and post_max_size
        // must be above the largest of these or uploads fail before validation.
        'voice_max_kb' => 10240,
        'file_max_kb' => 20480,
        'voice_max_seconds' => 1800,
    ],

    // Voice notes recorded in a browser (WebM/Ogg Opus) are converted to AAC .m4a
    // so iPhones can play them. Needs ffmpeg on the server; without it the
    // original recording is kept.
    'voice' => [
        'transcode' => env('GOCHA_VOICE_TRANSCODE', true),
        'ffmpeg_path' => env('GOCHA_FFMPEG_PATH', 'ffmpeg'),
        'ffprobe_path' => env('GOCHA_FFPROBE_PATH', 'ffprobe'),
        'transcode_timeout_seconds' => 20,
    ],

    // Voice-note transcription (2-08, docs/design/transcription.md). Off by default.
    // Runs only on a real queue (never inside a request) and only when the sender
    // and the viewer allow AI processing.
    'transcription' => [
        'enabled' => (bool) env('GOCHA_TRANSCRIPTION_ENABLED', false),
        // https://developers.openai.com/api/docs/guides/speech-to-text (read 2026-12-11):
        // gpt-transcribe is the recommended model and returns the detected language.
        'model' => env('GOCHA_TRANSCRIPTION_MODEL', 'gpt-transcribe'),
        // One attempt; the job (85 s) must end inside the queue's retry_after (90 s).
        'timeout' => 60,
        // Own budget, separate from the chat completions one.
        'hourly_budget' => (int) env('GOCHA_TRANSCRIPTION_HOURLY_BUDGET', 120),
        // Per sender per day: seconds of audio (measured on the server with
        // ffprobe, or estimated from the file size) and number of notes.
        'daily_seconds_per_user' => (int) env('GOCHA_TRANSCRIPTION_DAILY_SECONDS', 3600),
        'daily_notes_per_user' => (int) env('GOCHA_TRANSCRIPTION_DAILY_NOTES', 200),
        // Without ffprobe the duration is estimated at this many bytes per second
        // (32 kbps; phone and browser voice notes are 32-64 kbps, so this overestimates).
        'estimate_bytes_per_second' => 4000,
        // Translations of transcripts: own hourly budget, never opens the shared circuit.
        'translation_hourly_budget' => (int) env('GOCHA_TRANSCRIPTION_TRANSLATION_HOURLY_BUDGET', 120),
        // OpenAI refuses files above 25 MB; voice notes are capped at 10 MB anyway.
        'max_bytes' => 25 * 1024 * 1024,
        // Translations made ahead in the job for the audience's languages.
        'max_translation_languages' => 4,
    ],

    // Safe website reader (3-04, docs/design/website-reader.md). Reads a business
    // owner's own website in a queued job. Everything it returns is untrusted.
    'website_reader' => [
        // Off unless turned on: it makes outbound requests to user-chosen addresses
        // and needs its own queue worker (docs/design/website-reader.md).
        'enabled' => (bool) env('GOCHA_WEBSITE_READER_ENABLED', false),
        // This server's own public IPv4 and IPv6 (IPs or CIDRs, comma-separated).
        // Refused like internal addresses, so nothing listening on the VPS's public
        // address can be reached through the reader.
        'blocked_addresses' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('GOCHA_WEBSITE_READER_BLOCKED_IPS', ''))
        ), static fn (string $entry): bool => $entry !== '')),
        // Sent on every request and matched in robots.txt by its product token.
        'user_agent' => 'GochaBot/1.0 (+https://gocha.ai)',
        'robots_token' => 'gochabot',
        // Seconds. One request: connect, then the whole transfer. One job: deadline.
        // The job (85 s) must end inside the queue's retry_after (90 s).
        'connect_timeout' => 5,
        'request_timeout' => 10,
        'deadline' => 45,
        // Each hop is validated again (address, port, scheme, robots.txt).
        'max_redirects' => 3,
        // Per response, cut off while streaming. Counted after decompression.
        'max_bytes' => 2 * 1024 * 1024,
        'robots_max_bytes' => 512 * 1024,
        // Home page plus up to four same-site pages (menu, prices, hours, contact, about).
        'max_pages' => 5,
        // Pages, robots.txt files and every redirect hop.
        'max_requests' => 16,
        // Pause between pages of one site.
        'page_delay_ms' => (int) env('GOCHA_WEBSITE_READER_PAGE_DELAY_MS', 500),
        // Per page, in characters.
        'max_text_chars' => 15000,
        'max_images' => 40,
        // The whole stored result, JSON-encoded. Over it, JSON-LD is dropped first, then text is cut.
        'max_result_bytes' => 1024 * 1024,
        // New reads per hour.
        'per_business_per_hour' => (int) env('GOCHA_WEBSITE_READER_PER_BUSINESS_PER_HOUR', 3),
        'per_user_per_hour' => (int) env('GOCHA_WEBSITE_READER_PER_USER_PER_HOUR', 6),
        // One worker reads one site at a time, up to 45 s each: 30 an hour leaves headroom.
        'global_per_hour' => (int) env('GOCHA_WEBSITE_READER_GLOBAL_PER_HOUR', 30),
        // A read still queued or running after this long is reported as failed.
        'stale_after_seconds' => 600,
        // Older reads of a business are deleted when a new one starts.
        'keep_reads' => 5,
    ],

    'business_extraction' => [
        // 3-05 (docs/design/business-extraction.md). Off unless turned on: it sends
        // website text and the owner's menu files to OpenAI. Runs on the
        // `business-extraction` queue, served by the gocha-website-reader worker.
        'enabled' => (bool) env('GOCHA_BUSINESS_EXTRACTION_ENABLED', false),
        // Models (https://developers.openai.com/api/docs/models, read 2026-12-11).
        // Both accept text and image input, support Structured Outputs (json_schema)
        // and the Chat Completions endpoint. Website text: gpt-6-luna, the low-cost
        // tier for high-volume text work. Menu photos and PDF pages: gpt-6.1-terra,
        // the tier described for visual reasoning; small prices on a photographed
        // menu are where a cheap model misreads.
        'text_model' => env('GOCHA_BUSINESS_EXTRACTION_TEXT_MODEL', 'gpt-6-luna'),
        'vision_model' => env('GOCHA_BUSINESS_EXTRACTION_VISION_MODEL', 'gpt-6.1-terra'),
        // Sent as reasoning_effort; empty = not sent (for a model that does not take it).
        'reasoning_effort' => env('GOCHA_BUSINESS_EXTRACTION_REASONING_EFFORT', 'low'),
        // Image detail for menu photos: small print needs high.
        'image_detail' => 'high',
        // One HTTP attempt per call. The job (85 s) must end inside the queue's
        // retry_after (90 s); each job makes at most one call.
        'timeout' => 70,
        'max_output_tokens' => 12000,
        // Own hourly budget of OpenAI calls (at most two per extraction); never opens
        // the shared circuit, so it cannot starve Catch Up or translation.
        'hourly_budget' => (int) env('GOCHA_BUSINESS_EXTRACTION_HOURLY_BUDGET', 60),
        // New extractions. Counted atomically like the website reader's limits.
        'per_business_per_hour' => (int) env('GOCHA_BUSINESS_EXTRACTION_PER_BUSINESS_PER_HOUR', 3),
        'per_business_per_day' => (int) env('GOCHA_BUSINESS_EXTRACTION_PER_BUSINESS_PER_DAY', 10),
        'per_user_per_hour' => (int) env('GOCHA_BUSINESS_EXTRACTION_PER_USER_PER_HOUR', 6),
        'global_per_hour' => (int) env('GOCHA_BUSINESS_EXTRACTION_GLOBAL_PER_HOUR', 30),
        // Website text sent to the model, in characters (all pages together, JSON-LD included).
        'max_input_chars' => 60000,
        // Owner uploads (menu or price-list photos and PDFs), on the private disk.
        'upload_max_kb' => 10240,
        // PDFs are smaller: their pages are counted by a byte scan during the request.
        'pdf_max_kb' => 5120,
        'max_uploads_per_business' => 10,
        'max_pdf_pages' => 10,
        'max_image_pixels' => 40_000_000,
        // Optional server tool for the PDF page count: the path of poppler's
        // `pdfinfo` (apt: poppler-utils) or of `qpdf`. When set and executable,
        // its count is used (5 s timeout) instead of the byte scan, which refuses
        // any PDF it cannot count with certainty. Not required.
        'pdfinfo_path' => env('GOCHA_PDFINFO_PATH') ?: null,
        // Photos are re-encoded with GD before they are stored (no EXIF, GPS or
        // other metadata reaches OpenAI). Longest side: OpenAI's `high` detail
        // fits an image into 2048 x 2048 anyway.
        'image_max_edge' => 2048,
        'image_jpeg_quality' => 90,
        // Seconds an upload waits for the business's lock (count, store, insert).
        'upload_lock_wait' => 5,
        // Uploads and drafts are deleted after a successful apply, or after this
        // many days by `gocha:business-drafts-prune` (daily).
        'retention_days' => (int) env('GOCHA_BUSINESS_EXTRACTION_RETENTION_DAYS', 30),
        // One extraction: files and pages (an image is one page) and bytes sent.
        'max_files_per_run' => 8,
        'max_pages_per_run' => 20,
        'max_bytes_per_run' => 20 * 1024 * 1024,
        // Output caps, applied by code after the model answers.
        'max_items' => 150,
        'description_max' => 2000,
        'address_max' => 255,
        'phone_max' => 32,
        'email_max' => 254,
        'max_hours_entries' => 21,
        // A draft still queued or running after this long is reported as failed.
        'stale_after_seconds' => 900,
        // Older drafts of a business are deleted when a new one starts.
        'keep_drafts' => 5,
    ],

    // Business photos (3-07, docs/design/business-photos.md).
    'business_photos' => [
        // Photos per listing, the cover included. Pending website imports count.
        'max_photos' => (int) env('GOCHA_BUSINESS_PHOTOS_MAX', 12),
        // Owner upload, checked by content after the size check.
        'max_upload_kb' => 10 * 1024,
        // One website image, cut off while streaming by SafeFetcher (image mode).
        'max_download_bytes' => 8 * 1024 * 1024,
        // Refused from the header before decoding (decompression bombs).
        'max_pixels' => 32_000_000,
        // Stored JPEG: longest side, quality. Shorter side below min_edge is refused (icons, spacers).
        'max_edge' => 2048,
        'min_edge' => 160,
        'jpeg_quality' => 85,
        // One website image download: requests (first + redirects) come from website_reader.max_redirects.
        'download_deadline' => 30,
        // Website images per hour, counted per image (like website reads, atomic).
        'import_per_business_per_hour' => (int) env('GOCHA_BUSINESS_PHOTOS_IMPORT_PER_BUSINESS_PER_HOUR', 30),
        'import_per_user_per_hour' => (int) env('GOCHA_BUSINESS_PHOTOS_IMPORT_PER_USER_PER_HOUR', 40),
        'import_global_per_hour' => (int) env('GOCHA_BUSINESS_PHOTOS_IMPORT_GLOBAL_PER_HOUR', 300),
        // An import still pending after this long is reported as failed (no worker).
        'stale_after_seconds' => 600,
        // Stored on every photo with who ticked it and when. Change it when the wording changes.
        'rights_statement' => 'owner-rights-2026-12',
    ],

    'gocha_ai' => [
        'max_history' => 20,
        'max_tokens' => 600,
        // 4-08 "Find it" (docs/design/ai-pipeline.md section 16): Gocha AI chat may
        // call the read-only `find_messages` tool, and search gets a "Find it"
        // section. Off unless this, GOCHA_AI_PIPELINE_ENABLED and
        // GOCHA_AI_RETRIEVAL_ENABLED are all on; then every Gocha AI turn of a
        // person who may use retrieval is paid through AiGate as `assistant_chat`.
        'find_it' => [
            'enabled' => (bool) env('GOCHA_AI_FIND_IT_ENABLED', false),
            // Model calls that may ask for the tool; one more call answers without tools.
            'max_tool_rounds' => 2,
            // Results one tool call returns to the model, and messages one answer may cite.
            'tool_results' => 8,
            'max_cited' => 5,
            // Results of the "Find it" section in search.
            'search_results' => 10,
        ],
    ],

    'catch_up' => [
        'schedule_minutes' => 5,
        'max_run_seconds' => 240,
        'lock_domain' => 'catch-up-generate',
        'lock_seconds' => 240,
        'max_messages_per_conversation' => 20,
        'max_calls_per_run' => 40,
        'heartbeat_stale_minutes' => 20,
        'watchdog_skip_threshold' => 3,
        'client_poll_seconds' => 60,
        // 4-05: most "needs attention" + "follow up" items kept per chat.
        'max_items_per_conversation' => 6,
        // 4-05: a voice-note transcript (2-08) is cut to this many characters in the prompt.
        'transcript_max_chars' => 1500,
        // Most output tokens of a per-chat brief on the shipped path (pipeline off);
        // with the pipeline on, `ai_pipeline.features.catch_up.max_output_tokens` applies.
        'max_output_tokens' => 600,
        // Where the "needs attention" / "follow up" items of GET /api/catch-up come
        // from (App\Services\CatchUp\Items\CatchUpItemSource). 4-06: the briefs' items
        // with their signal, minus resolved and dismissed ones (AttentionItemSource);
        // with `gocha.attention.enabled` off it returns exactly what BriefItemSource
        // does. The response shape and the read-time visibility check stay the same.
        'item_source' => \App\Services\CatchUp\Items\AttentionItemSource::class,
        // 4-05 overall summary: one call over a reader's per-chat summaries (never raw
        // messages). Needs the AI pipeline flag (it is paid through AiGate as feature
        // `catch_up_overview`); with the flag off the app shows the old briefing line.
        'overview' => [
            'enabled' => (bool) env('GOCHA_CATCH_UP_OVERVIEW_ENABLED', true),
            // At least this many chat summaries, otherwise the one summary says it all.
            'min_conversations' => 2,
            // The newest this many chat summaries go into the prompt.
            'max_conversations' => 12,
            // An overview younger than this is not rewritten, even when a brief changed.
            'min_refresh_seconds' => 900,
            // Overviews written per sweep run at most (after the per-chat briefs).
            'max_per_run' => 10,
        ],
    ],

    // 4-06 attention / follow-up detection (docs/design/ai-pipeline.md section 15).
    // Off unless turned on, and only with the AI pipeline flag on as well. It adds
    // no model call: the per-chat Catch Up brief also names each item's signal.
    'attention' => [
        'enabled' => (bool) env('GOCHA_ATTENTION_ENABLED', false),
        // A deadline is shown until this many days after its date (the reader's
        // time zone is unknown; dates are UTC).
        'deadline_grace_days' => 1,
        // A date the model gives must lie between the message's day minus one and
        // this many days after it; anything else is dropped (the item stays).
        'max_due_days_ahead' => 366,
        // Dismiss and undo, per user per minute.
        'dismiss_per_minute' => 60,
        'eval' => [
            // The labelled set `gocha:ai-eval attention` runs.
            'fixture' => resource_path('ai-eval/attention.json'),
            // PLACEHOLDERS until agreed with the client: `--enforce` fails the
            // command when a signal is below either number.
            'thresholds' => [
                'precision' => 0.80,
                'recall' => 0.70,
            ],
        ],
    ],

    // 4-07 suggested replies (docs/design/ai-pipeline.md section 17). Off unless
    // turned on, and only with the AI pipeline flag on as well. They exist only
    // for chats 4-06 flagged, so GOCHA_ATTENTION_ENABLED must be on too. Paid
    // through AiGate as feature `suggested_replies` (budget and tier below).
    'suggested_replies' => [
        'enabled' => (bool) env('GOCHA_SUGGESTED_REPLIES_ENABLED', false),
        // The newest this many visible messages of the chat go into the prompt.
        'context_messages' => 8,
        // And this many of the reader's own earlier typed messages, for tone only.
        'style_messages' => 5,
        // Caps on untrusted text in the prompt (characters).
        'message_chars' => 500,
        'style_chars' => 200,
        'transcript_chars' => 6000,
        // An option longer than this is dropped (the prompt asks for 80).
        'max_chars' => 120,
        // At most one generation per reader and chat in this many seconds. Kept in the
        // cache per reader and chat (not on the row, which a purge or a delete for
        // everyone removes), so deleting the row does not allow a new paid call.
        'min_refresh_seconds' => 60,
        // A hidden question stays hidden this long (a cache marker per reader, chat and
        // question; it holds no text, so purges leave it).
        'dismissal_ttl_seconds' => 7 * 24 * 3600,
        // Generations one user may have in flight at once; more get nothing for now.
        'max_in_flight' => 2,
        // A prompt whose answer was unusable is not paid for again for this long.
        'failure_cooldown_seconds' => 900,
        // GET and DELETE, per user per minute.
        'per_minute' => 30,
        'eval' => [
            // The set `gocha:ai-eval suggested-replies` runs.
            'fixture' => resource_path('ai-eval/suggested-replies.json'),
        ],
    ],

    // 4-10 business assistant (docs/design/ai-pipeline.md section 19). Off unless
    // turned on, and only with the AI pipeline flag on as well (every call is paid
    // through AiGate as feature `business_assistant`). Each business also has its
    // own switch, `business_listings.assistant_enabled`, default off.
    'business_assistant' => [
        'enabled' => (bool) env('GOCHA_BUSINESS_ASSISTANT_ENABLED', false),
        // One answer per burst: the first customer message opens the window, later
        // ones ride along. Seconds. Fixed from the first message (not sliding).
        'debounce_seconds' => 20,
        // Silent while the owner is around: a message the owner wrote (by hand) in
        // the last this many minutes, the owner typing, or the owner having read
        // the chat after the customer's newest message.
        'owner_quiet_minutes' => 10,
        // One hand-over notice per conversation in this window; the assistant then
        // stays silent in that chat for the rest of it.
        'handover_window_minutes' => 60,
        // Model calls per conversation per hour and per business per day (counted
        // before the call). At the cap: silent, never an error to the customer.
        'max_calls_per_conversation_hour' => 6,
        'max_calls_per_business_day' => (int) env('GOCHA_BUSINESS_ASSISTANT_DAILY_CALLS', 200),
        // What goes into the prompt (untrusted text is capped by PromptBuilder).
        'customer_messages' => 5,
        'message_chars' => 1000,
        'catalog_items' => 80,
        'item_description_chars' => 300,
        'profile_description_chars' => 1500,
        // An answer longer than this is not sent (hand-over instead).
        'reply_chars' => 700,
        'eval' => [
            // The set `gocha:ai-eval business-assistant` runs.
            'fixture' => resource_path('ai-eval/business-assistant.json'),
        ],
    ],

    // AI pipeline (4-01, docs/design/ai-pipeline.md). Off unless turned on.
    // New message -> one debounced job per conversation on the `ai` queue ->
    // AiGate (consent, circuit breaker, budgets) -> consumers. Money is in
    // integer micro-units: 1 000 000 = 1 US dollar.
    'ai_pipeline' => [
        'enabled' => (bool) env('GOCHA_AI_PIPELINE_ENABLED', false),
        // Own queue and worker (`gocha-ai`), so model calls never hold back push
        // and broadcasts (default) or the website reader.
        'queue' => 'ai',
        // Message types that start work. Not: emoji, call, order, reservation.
        'trigger_types' => ['text', 'image', 'voice', 'file', 'offer', 'poll', 'rsvp', 'ride'],
        // One pending job per conversation: the first message starts the window,
        // later ones ride along. Seconds.
        'debounce' => [
            'direct_seconds' => 20,
            'group_seconds' => 60,
            // A conversation with this many messages inside busy_window_seconds waits longer.
            'busy_messages' => 30,
            'busy_window_seconds' => 300,
            'busy_seconds' => 180,
        ],
        'job' => [
            // Paid calls per job; the rest is picked up by a follow-up job.
            'max_calls' => 12,
            // No new call starts after this many seconds (job timeout 85, retry_after 90).
            'max_seconds' => 50,
        ],
        // Jobs waiting on the `ai` queue. At soft only features with priority
        // high or above run; at hard nothing is queued (the sweep catches up).
        'backpressure' => [
            'soft_depth' => (int) env('GOCHA_AI_QUEUE_SOFT_DEPTH', 200),
            'hard_depth' => (int) env('GOCHA_AI_QUEUE_HARD_DEPTH', 1000),
        ],
        // START VALUES, not approved by the client. Set them from one week of
        // measured traffic (docs/PLAN.md Phase 4 release gate).
        'budgets' => [
            'user_daily_micros' => (int) env('GOCHA_AI_BUDGET_USER_DAILY_MICROS', 50_000),
            'global_daily_micros' => (int) env('GOCHA_AI_BUDGET_GLOBAL_DAILY_MICROS', 5_000_000),
            'global_monthly_micros' => (int) env('GOCHA_AI_BUDGET_GLOBAL_MONTHLY_MICROS', 100_000_000),
            // From this share of the global daily budget every call uses the cheap tier.
            'saver_percent' => 80,
            // Email once when the global daily budget passes this share.
            'warn_percent' => 80,
        ],
        // priority: low < normal < high < interactive (degrade order, lowest first).
        // ceiling_percent: the share of the global budgets this feature may spend into.
        // estimate_micros: taken before a call, corrected to the real cost after it.
        // suggested_replies (4-07) has no consumer: it is made on request, through the gate.
        // Only catch_up has a consumer today; the others are reserved for 4-03..4-07.
        'features' => [
            'catch_up' => [
                'priority' => 'high',
                'tier' => 'cheap',
                'ceiling_percent' => 95,
                'daily_micros' => (int) env('GOCHA_AI_BUDGET_CATCH_UP_DAILY_MICROS', 3_000_000),
                'estimate_micros' => 800,
                // 4-05: the brief also carries "needs attention" / "follow up" items.
                'max_output_tokens' => 600,
            ],
            // 4-05: the overall Catch Up summary, one call per reader over their
            // per-chat summaries. Below catch_up in the degrade order: the per-chat
            // briefs matter more and keep running when this one stops.
            'catch_up_overview' => [
                'priority' => 'normal',
                'tier' => 'cheap',
                'ceiling_percent' => 90,
                'daily_micros' => (int) env('GOCHA_AI_BUDGET_CATCH_UP_OVERVIEW_DAILY_MICROS', 500_000),
                'estimate_micros' => 400,
                'max_output_tokens' => 250,
            ],
            'retrieval_index' => [
                'priority' => 'normal',
                'tier' => 'cheap',
                'ceiling_percent' => 90,
                'daily_micros' => (int) env('GOCHA_AI_BUDGET_RETRIEVAL_DAILY_MICROS', 1_000_000),
                'estimate_micros' => 100,
                'max_output_tokens' => 0,
            ],
            'attention' => [
                'priority' => 'normal',
                'tier' => 'cheap',
                'ceiling_percent' => 90,
                'daily_micros' => (int) env('GOCHA_AI_BUDGET_ATTENTION_DAILY_MICROS', 1_000_000),
                'estimate_micros' => 600,
                'max_output_tokens' => 300,
            ],
            'suggested_replies' => [
                'priority' => 'low',
                'tier' => 'cheap',
                'ceiling_percent' => 80,
                'daily_micros' => (int) env('GOCHA_AI_BUDGET_REPLIES_DAILY_MICROS', 500_000),
                'estimate_micros' => 500,
                // 4-07: three options of up to 120 characters; Hebrew, Arabic and
                // Russian take about one token per two characters.
                'max_output_tokens' => 300,
            ],
            // 4-10: answers to customers in business chats, made by a queued job.
            // Paid for the customer (their consent and daily budget apply); the
            // business has its own call cap in gocha.business_assistant.
            'business_assistant' => [
                'priority' => 'normal',
                'tier' => 'cheap',
                'ceiling_percent' => 90,
                'daily_micros' => (int) env('GOCHA_AI_BUDGET_BUSINESS_ASSISTANT_DAILY_MICROS', 1_000_000),
                'estimate_micros' => 1_500,
                'max_output_tokens' => 400,
            ],
            'assistant_chat' => [
                'priority' => 'interactive',
                'tier' => 'cheap',
                'ceiling_percent' => 100,
                'daily_micros' => (int) env('GOCHA_AI_BUDGET_ASSISTANT_DAILY_MICROS', 2_000_000),
                'estimate_micros' => 1_000,
                'max_output_tokens' => 600,
            ],
        ],
        // Feature class => handler. Each handler calls OpenAI only through AiGate::run.
        // The retrieval indexer (4-03) is only listed while GOCHA_AI_RETRIEVAL_ENABLED is
        // on, so with it off the pipeline queues and runs exactly what it did before.
        'consumers' => array_filter([
            'catch_up' => \App\Services\Ai\Pipeline\Consumers\CatchUpConsumer::class,
            'retrieval_index' => env('GOCHA_AI_RETRIEVAL_ENABLED', false)
                ? \App\Services\Ai\Pipeline\Consumers\RetrievalIndexConsumer::class
                : null,
        ]),
        // Conversation types each consumer handles (all when missing). A message in a
        // conversation no consumer handles queues nothing. Catch Up leaves out the
        // broadcast list itself: only its owner sees it, and the copies land in direct chats.
        'consumer_types' => [
            'catch_up' => ['dm', 'group'],
            'retrieval_index' => ['dm', 'group'],
        ],
        // Model per tier. The cheap tier is the default for every feature.
        'tiers' => [
            'cheap' => env('GOCHA_AI_MODEL_CHEAP', env('OPENAI_CATCH_UP_MODEL', 'gpt-4o-mini')),
            'standard' => env('GOCHA_AI_MODEL_STANDARD', 'gpt-6-luna'),
            'premium' => env('GOCHA_AI_MODEL_PREMIUM', 'gpt-6.1-terra'),
        ],
        // Micro-dollars per 1000 tokens [input, output]. CHECK AGAINST THE
        // PROVIDER'S PRICE PAGE before turning the pipeline on: these are start
        // values. A model missing here is charged at default_price (set high on purpose).
        'prices' => [
            'gpt-4o-mini' => [150, 600],
            // Embeddings (4-03): input only. START VALUE, check the price page.
            'text-embedding-3-small' => [20, 0],
        ],
        'default_price' => [5_000, 15_000],
        // Circuit breaker around every OpenAI call while the pipeline is on.
        'breaker' => [
            'window_seconds' => 300,
            // Fewer finished calls than this in the window never trip it.
            'min_calls' => 10,
            'failure_percent' => 50,
            // A chat call slower than this counts as slow.
            'slow_ms' => 12_000,
            'slow_percent' => 60,
            // First pause; doubles on each failed probe up to the maximum.
            'open_seconds' => 120,
            'max_open_seconds' => 900,
            // One probe call is let through per this many seconds while half-open.
            'probe_seconds' => 60,
        ],
        // Catch Up fed by the pipeline: a brief younger than this is left for later.
        'catch_up' => [
            'min_refresh_seconds' => 120,
            // A brief that failed (bad answer, 4xx, outage) is not tried again for the same
            // latest message until this many seconds passed; a newer message retries at once.
            'failure_cooldown_seconds' => 900,
        ],
        // gocha:ai-reservations-expire closes ledger rows still `reserved` after this
        // many minutes (their worker died between reserve and settle).
        'stale_reservation_minutes' => 15,
    ],

    // Retrieval (4-03, docs/design/ai-retrieval.md): an index of consented chat
    // content and the "find it" search over it. Built off. It also needs the
    // pipeline flag (every embedding call goes through AiGate) and, for anyone
    // to be indexed, consent version 2.
    'ai_retrieval' => [
        'enabled' => (bool) env('GOCHA_AI_RETRIEVAL_ENABLED', false),
        // 'blob' works on every database (MariaDB 10.11, SQLite): exact cosine in PHP
        // over a bounded candidate set. 'mariadb_vector' needs MariaDB 11.7+ (same table,
        // the database computes the distance); on an older server it falls back to blob.
        // Check with `php artisan gocha:ai-retrieval check`.
        'store' => env('GOCHA_AI_RETRIEVAL_STORE', 'blob'),
        // START VALUES. The model's price is in gocha.ai_pipeline.prices. Changing the
        // model or the dimensions makes the old rows unusable until they are indexed again.
        'embedding_model' => env('GOCHA_AI_EMBEDDING_MODEL', 'text-embedding-3-small'),
        'dimensions' => (int) env('GOCHA_AI_EMBEDDING_DIMENSIONS', 512),
        'chunk' => [
            // Characters per chunk and shared between neighbours.
            'max_chars' => 800,
            'overlap_chars' => 100,
            // Shorter texts ("ok", "thanks") are left to keyword search.
            'min_chars' => 12,
            // A longer source is cut off here (a pasted document).
            'max_source_chars' => 20_000,
        ],
        'index' => [
            // Chunks per embeddings call, and messages looked at per job: a window
            // of this many sequence numbers of the conversation.
            'batch_chunks' => 64,
            'scan_messages' => 200,
            // A window with nothing to embed (emoji, calls, senders who did not agree)
            // costs no call: the job moves on through up to this many of them.
            'max_empty_windows' => 10,
            // Older messages are not indexed.
            'history_days' => 365,
            // OWNER DECISION (interim, until the lawyer rules): false = a message is
            // indexed only when it was sent after its sender agreed to the wording
            // retrieval needs (consent version 2); nothing older is backfilled. Set
            // true only if the lawyer approves a backfill and the version 2 wording
            // says so. docs/design/ai-retrieval.md section 5.
            'index_before_consent' => (bool) env('GOCHA_AI_RETRIEVAL_INDEX_BEFORE_CONSENT', false),
            // A message put aside (its sender's daily budget was spent, a call failed) is tried again after this.
            'retry_minutes' => 30,
            'max_attempts' => 5,
        ],
        'search' => [
            // The blob store scores at most this many of the newest chunks of the asker's conversations.
            'candidate_limit' => 2000,
            // Keyword matches read per page (newest first) and at most this many pages
            // when consent or the hit checks leave too few results.
            'keyword_limit' => 200,
            'keyword_pages' => 3,
            // A vector hit below this cosine similarity is not a match.
            'min_similarity' => 0.25,
            'default_limit' => 10,
            'max_limit' => 25,
            'snippet_chars' => 200,
            'max_query_chars' => 300,
        ],
    ],

    'alerts' => [
        'to' => env('GOCHA_ALERT_EMAIL', 'nate@wefoundd.com'),
    ],

    'ai' => [
        // 4-02, docs/design/ai-consent.md. Read by App\Services\Ai\Pipeline\AiConsent only.
        'consent' => [
            // The consent wording the app asks for today. 1 = the shipped wording
            // (translation, Catch Up, Gocha AI: text goes to OpenAI). 2 = the
            // always-on wording, which is a DRAFT THAT NEEDS LAWYER REVIEW: keep
            // this at 1 until the lawyer approved the copy. Raising it makes the
            // app ask users on an older version again; it never takes anything
            // away from them. Capped at latest_version.
            'required_version' => (int) env('GOCHA_AI_CONSENT_REQUIRED_VERSION', 1),
            // The newest wording this build ships copy for.
            'latest_version' => 2,
            // The lowest consent version each feature needs. A feature that is
            // not listed needs default_version (fail closed: the newest scope).
            'feature_versions' => [
                'translation' => 1,
                'catch_up' => 1,
                // 4-05: the overall summary is Catch Up text again (the reader's own
                // chat summaries), same provider and purpose: the shipped wording.
                'catch_up_overview' => 1,
                'assistant_chat' => 1,
                'transcription' => 1,
                'business_draft' => 1,
                'retrieval_index' => 2,
                'attention' => 2,
                'suggested_replies' => 2,
                // 4-10: the customer's messages are read without a tap of theirs.
                'business_assistant' => 2,
            ],
            'default_version' => 2,
            // Classes that delete one kind of AI-derived data when a user
            // withdraws (App\Services\Ai\Consent\AiDerivedDataPurger). 4-03 adds
            // its embeddings purger here.
            // gocha:ai-consent-purge-retry (every 5 minutes) runs the purge again for
            // users whose `ai_purge_pending_at` is older than this, up to the batch per run.
            'purge_retry_after_minutes' => 5,
            'purge_retry_batch' => 50,
            'purgers' => [
                App\Services\Ai\Consent\Purgers\CatchUpBriefPurger::class,
                // 4-06: the person's dismissed Catch Up items.
                App\Services\Ai\Consent\Purgers\CatchUpDismissalPurger::class,
                // 4-07: replies suggested to the person, and in chats they wrote in.
                App\Services\Ai\Consent\Purgers\SuggestedReplyPurger::class,
                App\Services\Ai\Consent\Purgers\TranscriptPurger::class,
                App\Services\Ai\Consent\Purgers\MessageTranslationPurger::class,
                App\Services\Ai\Consent\Purgers\BusinessDraftPurger::class,
                // 4-03: embeddings made from the person's messages, file names and transcripts.
                App\Services\Ai\Consent\Purgers\RetrievalEmbeddingPurger::class,
                // 4-10: automated answers in the person's business chats (as a customer).
                App\Services\Ai\Consent\Purgers\BusinessAssistantPurger::class,
            ],
        ],
        // 4-04, docs/design/ai-prompt-safety.md. Caps on untrusted text in prompts
        // (characters) and the limits of the tool framework.
        'prompt' => [
            'catch_up_message_chars' => 4000,
            'catch_up_transcript_chars' => 120000,
            // 4-05: each string of the overall summary's input (per-chat summaries, chat names).
            'catch_up_overview_string_chars' => 1200,
            'translation_chars' => 20000,
            'chat_turn_chars' => 4000,
            'chat_reply_chars' => 8000,
        ],
        // A translation the output check refused is not asked for again for this
        // long (per message and target language), so a refused answer is paid once.
        'translation_refused_cooldown_seconds' => 86400,
        // Written bare ("Gocha.ai"), these are the product's name, not a link.
        'own_domains' => ['gocha.ai'],
        'tools' => [
            'max_calls_per_turn' => 4,
            // No table is open to a tool's own writes. AiGate's bookkeeping (ledger,
            // budget counters, cache) runs through ToolSideEffectGuard::bookkeeping(),
            // which allows only its own tables and statement shapes. List a table here
            // only if a tool truly must write it; the same tight shapes apply.
            'bookkeeping_tables' => [],
            // Hosts a tool run may call (embeddings for retrieval).
            'allowed_hosts' => ['api.openai.com'],
        ],
        'forbidden_characters' => ['—', '–'],
        'style_rules' => [
            'Do not use em dashes or en dashes as punctuation.',
            'Use commas, periods, or colons instead.',
        ],
    ],
];
