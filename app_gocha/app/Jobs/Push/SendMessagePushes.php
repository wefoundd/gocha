<?php

namespace App\Jobs\Push;

use App\Services\Push\MessagePushService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Push notifications for newly created messages. Carries message ids only:
 * the text is read from the database when the job runs, so neither the queue
 * nor failed_jobs ever holds message content.
 */
class SendMessagePushes implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /**
     * @param  list<int>  $messageIds
     * @param  list<int>|null  $userIds  one part of a large audience; null = everyone
     */
    public function __construct(public array $messageIds, public ?array $userIds = null) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 30];
    }

    public function handle(MessagePushService $pushes): void
    {
        $pushes->deliver($this->messageIds, $this->userIds);
    }
}
