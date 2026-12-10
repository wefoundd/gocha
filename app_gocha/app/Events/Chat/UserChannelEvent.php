<?php

namespace App\Events\Chat;

use App\Support\RealtimeChannel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An event sent to the private channel of each listed user. The payload is
 * already shaped for those users, so one event can serve many of them.
 */
abstract class UserChannelEvent implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  list<int>  $userIds
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public array $userIds, public array $payload) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return array_map(
            fn (int $userId) => new PrivateChannel(RealtimeChannel::user($userId)),
            array_values($this->userIds),
        );
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return $this->payload;
    }

    abstract public function broadcastAs(): string;
}
