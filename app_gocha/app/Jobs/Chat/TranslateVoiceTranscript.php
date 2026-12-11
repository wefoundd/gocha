<?php

namespace App\Jobs\Chat;

use App\Services\Chat\ChatRealtime;
use App\Services\Chat\VoiceTranscriptionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Adds one translation to a finished voice-note transcript (2-08), through
 * the existing MessageTranslationService. Ids and a language code only.
 */
class TranslateVoiceTranscript implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 85;

    public function __construct(public int $messageId, public string $language) {}

    public function handle(VoiceTranscriptionService $transcripts, ChatRealtime $realtime): void
    {
        $message = $transcripts->translate($this->messageId, $this->language);
        if ($message !== null) {
            $realtime->messageUpdated($message, 'transcript');
        }
    }
}
