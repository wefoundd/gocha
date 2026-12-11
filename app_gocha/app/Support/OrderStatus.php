<?php

namespace App\Support;

/** Order states (3-10, docs/design/orders.md). Moves between them: OrderTransitions. */
final class OrderStatus
{
    public const DRAFT = 'draft';
    public const AWAITING_PAYMENT = 'awaiting_payment';
    public const PAID = 'paid';
    public const RECEIVED = 'received';
    public const PREPARING = 'preparing';
    public const OUT_FOR_DELIVERY = 'out_for_delivery';
    public const READY = 'ready';
    public const DELIVERED = 'delivered';
    public const COMPLETED = 'completed';
    public const CANCELLED = 'cancelled';
    public const EXPIRED = 'expired';
    public const REFUNDED = 'refunded';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::DRAFT, self::AWAITING_PAYMENT, self::PAID, self::RECEIVED, self::PREPARING,
            self::OUT_FOR_DELIVERY, self::READY, self::DELIVERED, self::COMPLETED,
            self::CANCELLED, self::EXPIRED, self::REFUNDED,
        ];
    }

    /**
     * Not paid yet: the order holds stock on a timer.
     *
     * @return list<string>
     */
    public static function unpaid(): array
    {
        return [self::DRAFT, self::AWAITING_PAYMENT];
    }

    /**
     * Nothing more happens to the order except, possibly, a refund webhook
     * (`refunded` from any of them). What a deleted customer typed is cleared
     * when an order reaches one of these (docs/design/orders.md section 9).
     *
     * @return list<string>
     */
    public static function terminal(): array
    {
        return [self::DELIVERED, self::COMPLETED, self::CANCELLED, self::EXPIRED, self::REFUNDED];
    }

    /**
     * Not finished: still unpaid, or paid and not yet handed over.
     *
     * @return list<string>
     */
    public static function open(): array
    {
        return array_values(array_diff(self::all(), self::terminal()));
    }

    /**
     * An order closed from one of these gives its stock back. From `preparing`
     * on the goods may already be made, so the owner recounts instead.
     *
     * @return list<string>
     */
    public static function restockable(): array
    {
        return [self::DRAFT, self::AWAITING_PAYMENT, self::PAID, self::RECEIVED];
    }

    /**
     * The list filters of the order screens (3-12): `group` on the order list
     * routes. Every status is in exactly one group. A business never sees a
     * draft, whatever the group.
     *
     * @return array<string, list<string>>
     */
    public static function listGroups(): array
    {
        return [
            'active' => [self::PAID, self::RECEIVED, self::PREPARING, self::OUT_FOR_DELIVERY, self::READY],
            'awaiting_payment' => [self::DRAFT, self::AWAITING_PAYMENT],
            'done' => [self::DELIVERED, self::COMPLETED],
            'cancelled' => [self::CANCELLED, self::EXPIRED, self::REFUNDED],
        ];
    }
}
