<?php

namespace App\Support;

/**
 * What one user did with one call.
 *
 * invited: may join but was not rung (a group member with a block between
 * them and the caller, or a member who joined the ongoing call later).
 */
final class CallParticipantState
{
    public const INVITED = 'invited';

    public const RINGING = 'ringing';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const MISSED = 'missed';

    public const LEFT = 'left';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::INVITED, self::RINGING, self::ACCEPTED, self::DECLINED, self::MISSED, self::LEFT];
    }
}
