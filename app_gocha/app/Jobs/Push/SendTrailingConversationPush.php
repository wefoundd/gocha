<?php

namespace App\Jobs\Push;

use App\Services\Push\MessagePushService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * The delayed half of the per-chat rate limit: when the collapse window
 * closes, push the newest message that was held back. Ids only.
 */
class SendTrailingConversationPush implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        public int $userId,
        public int $conversationId,
        public int $fromMessageId,
    ) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 30];
    }

    public function handle(MessagePushService $pushes): void
    {
        $pushes->deliverLatest($this->userId, $this->conversationId, $this->fromMessageId);
    }
}
