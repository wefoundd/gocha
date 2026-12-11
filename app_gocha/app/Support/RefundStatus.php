<?php

namespace App\Support;

/**
 * `order_refunds.status` (3-14). `created` is ours: the row exists and Stripe
 * has not answered yet. The rest are Stripe's refund statuses.
 */
final class RefundStatus
{
    public const CREATED = 'created';
    public const PENDING = 'pending';
    public const REQUIRES_ACTION = 'requires_action';
    public const SUCCEEDED = 'succeeded';
    public const FAILED = 'failed';
    public const CANCELED = 'canceled';

    public const SOURCE_SYSTEM = 'system';
    public const SOURCE_BUSINESS = 'business';
    public const SOURCE_DASHBOARD = 'dashboard';

    /**
     * Still holds its amount against the payment: money that went back or may
     * still go back.
     *
     * @return list<string>
     */
    public static function holding(): array
    {
        return [self::CREATED, self::PENDING, self::REQUIRES_ACTION, self::SUCCEEDED];
    }

    public static function fromStripe(?string $status): string
    {
        return in_array($status, [self::PENDING, self::REQUIRES_ACTION, self::SUCCEEDED, self::FAILED, self::CANCELED], true)
            ? $status
            : self::PENDING;
    }
}
