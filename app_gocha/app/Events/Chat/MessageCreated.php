<?php

namespace App\Events\Chat;

/** Payload: {conversationId, sequence, message} */
class MessageCreated extends UserChannelEvent
{
    public function broadcastAs(): string
    {
        return 'message.created';
    }
}
