<?php

namespace App\Support;

/**
 * The reason codes of the commerce audit trail (`commerce_transitions.reason`,
 * 3-10, docs/design/orders.md). A fixed set: CommerceService refuses to write
 * anything else, so the column (48 characters) never gets free text. What a
 * person typed goes in `note`.
 */
final class CommerceReason
{
    // Creation
    public const CREATED = 'created';
    public const RESERVATION_REQUESTED = 'reservation_requested';

    // Customer
    public const SUBMITTED = 'submitted';
    public const CUSTOMER_CANCELLED = 'customer_cancelled';

    // Business
    public const BUSINESS_UPDATE = 'business_update';
    public const BUSINESS_CANCELLED = 'business_cancelled';
    public const BUSINESS_DECLINED = 'business_declined';

    // A reservation's payment, moved with the reservation
    public const RESERVATION_CANCELLED = 'reservation_cancelled';
    public const RESERVATION_DECLINED = 'reservation_declined';
    public const RESERVATION_COMPLETED = 'reservation_completed';
    public const RESERVATION_NO_SHOW = 'reservation_no_show';
    public const RESERVATION_UNANSWERED = 'reservation_unanswered';

    // System
    public const NOTHING_TO_PAY = 'nothing_to_pay';
    public const PAYMENT_SUCCEEDED = 'payment_succeeded';
    public const LATE_PAYMENT = 'late_payment';
    public const PAYMENT_WINDOW_PASSED = 'payment_window_passed';
    public const PAYMENT_EXPIRED = 'payment_expired';
    public const UNANSWERED = 'unanswered';
    public const BUSINESS_DELETED = 'business_deleted';
    public const CUSTOMER_DELETED = 'customer_deleted';

    // Refund webhook (markOrderRefunded)
    public const REFUNDED = 'refunded';
    public const DISPUTE_LOST = 'dispute_lost';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::CREATED, self::RESERVATION_REQUESTED,
            self::SUBMITTED, self::CUSTOMER_CANCELLED,
            self::BUSINESS_UPDATE, self::BUSINESS_CANCELLED, self::BUSINESS_DECLINED,
            self::RESERVATION_CANCELLED, self::RESERVATION_DECLINED, self::RESERVATION_COMPLETED,
            self::RESERVATION_NO_SHOW, self::RESERVATION_UNANSWERED,
            self::NOTHING_TO_PAY, self::PAYMENT_SUCCEEDED, self::LATE_PAYMENT,
            self::PAYMENT_WINDOW_PASSED, self::PAYMENT_EXPIRED, self::UNANSWERED,
            self::BUSINESS_DELETED, self::CUSTOMER_DELETED,
            self::REFUNDED, self::DISPUTE_LOST,
        ];
    }

    /**
     * Reasons the refund webhook (3-14) may give `markOrderRefunded`: a refund
     * Gocha made, or a dispute the business lost.
     *
     * @return list<string>
     */
    public static function refund(): array
    {
        return [self::REFUNDED, self::DISPUTE_LOST];
    }

    public static function isValid(string $reason): bool
    {
        return in_array($reason, self::all(), true);
    }
}
