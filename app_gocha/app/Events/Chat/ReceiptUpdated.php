<?php

namespace App\Events\Chat;

/** Payload: {conversationId, kind, byUserId, upToSequence, at} */
class ReceiptUpdated extends UserChannelEvent
{
    public function broadcastAs(): string
    {
        return 'receipt';
    }
}
