<?php

namespace App\Services\Ai\Pipeline;

use RuntimeException;

/**
 * AiGate said no. The reason is a short code that is safe to log and show in
 * the admin; it never holds user content.
 */
class AiRefusedException extends RuntimeException
{
    public const DISABLED = 'disabled';

    public const CONSENT = 'consent';

    public const BREAKER_OPEN = 'breaker_open';

    public const GLOBAL_MONTH = 'global_month';

    public const GLOBAL_DAY = 'global_day';

    public const FEATURE_DAY = 'feature_day';

    public const USER_DAY = 'user_day';

    public function __construct(public readonly string $reason, public readonly string $feature = '')
    {
        parent::__construct('AI work refused: '.$reason);
    }

    /** True when the next user would be refused too, so a loop over users should stop. */
    public function stopsEveryone(): bool
    {
        return ! in_array($this->reason, [self::CONSENT, self::USER_DAY], true);
    }
}
