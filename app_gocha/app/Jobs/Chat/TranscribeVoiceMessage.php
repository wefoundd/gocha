<?php

namespace App\Jobs\Chat;

use App\Services\Chat\ChatRealtime;
use App\Services\Chat\VoiceTranscriptionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Transcribes one voice note (2-08). Carries the message id only: the audio
 * is read from private storage when the job runs, so neither the queue nor
 * failed_jobs ever holds audio or text. Errors end as "no transcript" inside
 * the service; the job itself does not retry (one paid call per note).
 */
class TranscribeVoiceMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** Below the queue's retry_after (90 s, config/queue.php) so it never runs twice. */
    public int $timeout = 85;

    public function __construct(public int $messageId) {}

    public function handle(VoiceTranscriptionService $transcripts, ChatRealtime $realtime): void
    {
        $message = $transcripts->transcribe($this->messageId);
        if ($message !== null) {
            $realtime->messageUpdated($message, 'transcript');
        }
    }

    public function failed(?Throwable $e): void
    {
        app(VoiceTranscriptionService::class)->markFailed($this->messageId);
    }
}
