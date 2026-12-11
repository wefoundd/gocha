<?php

namespace App\Jobs\Chat;

use App\Models\Message;
use App\Services\Chat\ChatRealtime;
use App\Services\Chat\VoiceTranscriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * A user turned AI processing off (2-08): wipe the transcripts of their voice
 * notes and tell the chats, in batches. Carries the user id only. Makes no
 * OpenAI call, so it may also run on a sync queue.
 */
class PurgeSenderTranscripts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const BATCH = 100;

    public int $tries = 3;

    public int $timeout = 85;

    /** @param  int|null  $before  Unix time of the withdrawal; only transcripts queued up to it go. */
    public function __construct(public int $userId, public ?int $before = null) {}

    public function handle(VoiceTranscriptionService $transcripts, ChatRealtime $realtime): void
    {
        $before = $this->before !== null ? CarbonImmutable::createFromTimestamp($this->before) : null;
        foreach (array_chunk($transcripts->purgeForSender($this->userId, $before), self::BATCH) as $ids) {
            Message::query()->with(['sender', 'transcript'])->whereIn('id', $ids)->get()
                ->each(fn (Message $message) => $realtime->messageUpdated($message, 'transcript'));
        }
    }
}
