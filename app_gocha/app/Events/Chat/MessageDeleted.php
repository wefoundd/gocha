<?php

namespace App\Events\Chat;

/** Payload: {conversationId, messageId, sequence, scope} */
class MessageDeleted extends UserChannelEvent
{
    public function broadcastAs(): string
    {
        return 'message.deleted';
    }
}
