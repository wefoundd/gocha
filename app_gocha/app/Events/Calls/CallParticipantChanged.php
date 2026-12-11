<?php

namespace App\Events\Calls;

use App\Events\Chat\UserChannelEvent;

/** Payload: {callId, conversationId, userId, state, reason, callState, at}. Ids and states only, never a token or a room name. */
class CallParticipantChanged extends UserChannelEvent
{
    public function broadcastAs(): string
    {
        return 'call.participant';
    }
}
