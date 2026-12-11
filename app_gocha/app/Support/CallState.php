<?php

namespace App\Support;

/**
 * States of a call (docs/design/calls-backend.md, section 3).
 *
 * ringing -> active -> ended, or ringing -> missed | declined | cancelled.
 * Only ringing and active are live; the other four are final.
 */
final class CallState
{
    public const RINGING = 'ringing';

    public const ACTIVE = 'active';

    public const ENDED = 'ended';

    public const MISSED = 'missed';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::RINGING, self::ACTIVE, self::ENDED, self::MISSED, self::DECLINED, self::CANCELLED];
    }

    /** @return list<string> */
    public static function live(): array
    {
        return [self::RINGING, self::ACTIVE];
    }

    public static function isLive(string $state): bool
    {
        return in_array($state, self::live(), true);
    }
}
