<?php

namespace App\Support;

/**
 * Realtime channel names (docs/design/realtime.md, section 2).
 * On the wire they carry the "private-" prefix.
 */
final class RealtimeChannel
{
    public static function user(int $userId): string
    {
        return 'user.'.$userId;
    }

    public static function conversation(int $conversationId): string
    {
        return 'conversation.'.$conversationId;
    }
}
