<?php

namespace App\Support;

/**
 * Realtime channel names (docs/design/realtime.md, section 2).
 * On the wire they carry the "private-" prefix.
 *
 * There is one channel per user and nothing else. A shared channel cannot
 * drop a member who was removed or blocked after subscribing, so every
 * event is sent to the users the server picks at that moment.
 */
final class RealtimeChannel
{
    public static function user(int $userId): string
    {
        return 'user.'.$userId;
    }
}
