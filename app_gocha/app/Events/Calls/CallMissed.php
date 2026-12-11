<?php

namespace App\Events\Calls;

use App\Events\Chat\UserChannelEvent;

/** Payload: the call fields plus {reason}. Ids and states only, never a token or a room name. */
class CallMissed extends UserChannelEvent
{
    public function broadcastAs(): string
    {
        return 'call.missed';
    }
}
