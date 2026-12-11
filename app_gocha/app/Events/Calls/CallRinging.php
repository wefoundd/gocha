<?php

namespace App\Events\Calls;

use App\Events\Chat\UserChannelEvent;

/** Payload: {callId, conversationId, kind, state, endReason, initiatorUserId, at}. Ids and states only, never a token or a room name. */
class CallRinging extends UserChannelEvent
{
    public function broadcastAs(): string
    {
        return 'call.ringing';
    }
}
