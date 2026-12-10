<?php

namespace App\Events\Chat;

/** Payload: {conversationId, kind, byUserId, upToSequence, at} */
class ReceiptUpdated extends ConversationChannelEvent
{
    public function broadcastAs(): string
    {
        return 'receipt';
    }
}
