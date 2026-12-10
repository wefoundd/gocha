<?php

namespace App\Events\Chat;

/** Payload: {conversationId, sequence, reason, message} */
class MessageUpdated extends UserChannelEvent
{
    public function broadcastAs(): string
    {
        return 'message.updated';
    }
}
