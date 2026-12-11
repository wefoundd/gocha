<?php

namespace App\Support;

/** What the owner sees for their Stripe account (3-14, design section 1.4). */
final class PaymentAccountStatus
{
    public const NOT_STARTED = 'not_started';
    public const INCOMPLETE = 'incomplete';
    public const PENDING_VERIFICATION = 'pending_verification';
    public const ACTIVE = 'active';
    public const ACTION_NEEDED = 'action_needed';
    public const RESTRICTED = 'restricted';
    public const DISCONNECTED = 'disconnected';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::NOT_STARTED, self::INCOMPLETE, self::PENDING_VERIFICATION, self::ACTIVE,
            self::ACTION_NEEDED, self::RESTRICTED, self::DISCONNECTED,
        ];
    }
}
