<?php

namespace App\Events\Chat;

/** Payload: {conversationId, userId, name, typing, ttlSeconds} */
class UserTyping extends ConversationChannelEvent
{
    public function broadcastAs(): string
    {
        return 'typing';
    }
}
