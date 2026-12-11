<?php

namespace App\Jobs\Push;

use App\Services\Push\MessagePushService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * The push for a status change of an order or reservation card (3-11). It
 * carries the card's message id, the accounts to tell, who made the change
 * and the status line ("Order: Preparing"); no item, address or note.
 */
class SendCommercePushes implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /**
     * @param  list<int>  $userIds
     */
    public function __construct(
        public int $messageId,
        public array $userIds,
        public ?int $actorId,
        public string $body,
    ) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 30];
    }

    public function handle(MessagePushService $pushes): void
    {
        $pushes->deliverCommerce($this->messageId, $this->userIds, $this->actorId, $this->body);
    }
}
