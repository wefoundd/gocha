<?php

namespace App\Events\Calls;

use App\Events\Chat\UserChannelEvent;

/** Payload: the call fields plus {byUserId}; the copy for the accepting user also has {deviceId}. Ids and states only, never a token or a room name. */
class CallAccepted extends UserChannelEvent
{
    public function broadcastAs(): string
    {
        return 'call.accepted';
    }
}
