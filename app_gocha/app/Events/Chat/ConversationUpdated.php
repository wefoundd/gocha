<?php

namespace App\Events\Chat;

/** Payload: {conversationId, reason} */
class ConversationUpdated extends UserChannelEvent
{
    public function broadcastAs(): string
    {
        return 'conversation.updated';
    }
}
