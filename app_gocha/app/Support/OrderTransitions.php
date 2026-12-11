<?php

namespace App\Support;

use App\Support\OrderActor as A;
use App\Support\OrderStatus as S;

/**
 * The order state machine (3-10, docs/design/orders.md): which status may
 * follow which, and who may make that move. CommerceService is the only
 * caller; nothing else writes `orders.status`.
 *
 * `paid`, `expired` and `refunded` are system moves: the payment webhook
 * (3-14) and the expiry job. No client request can make them. The system also
 * cancels any open order when an account is deleted (AccountDeletionService):
 * the business's owner (`business_deleted`) or an unpaid order's customer
 * (`customer_deleted`).
 */
final class OrderTransitions
{
    /** from => to => actors, for an ordinary order. */
    private const ORDER = [
        S::DRAFT => [
            S::AWAITING_PAYMENT => [A::CUSTOMER],
            S::CANCELLED => [A::CUSTOMER, A::SYSTEM],
            S::EXPIRED => [A::SYSTEM],
        ],
        S::AWAITING_PAYMENT => [
            S::PAID => [A::SYSTEM],
            S::CANCELLED => [A::CUSTOMER, A::BUSINESS, A::SYSTEM],
            S::EXPIRED => [A::SYSTEM],
        ],
        S::PAID => [
            S::RECEIVED => [A::BUSINESS],
            S::CANCELLED => [A::BUSINESS, A::SYSTEM],
            S::REFUNDED => [A::SYSTEM],
        ],
        S::RECEIVED => [
            S::PREPARING => [A::BUSINESS],
            S::CANCELLED => [A::BUSINESS, A::SYSTEM],
            S::REFUNDED => [A::SYSTEM],
        ],
        S::PREPARING => [
            S::OUT_FOR_DELIVERY => [A::BUSINESS],
            S::READY => [A::BUSINESS],
            S::CANCELLED => [A::BUSINESS, A::SYSTEM],
            S::REFUNDED => [A::SYSTEM],
        ],
        S::OUT_FOR_DELIVERY => [
            S::DELIVERED => [A::BUSINESS],
            S::CANCELLED => [A::BUSINESS, A::SYSTEM],
            S::REFUNDED => [A::SYSTEM],
        ],
        S::READY => [
            S::COMPLETED => [A::BUSINESS],
            S::CANCELLED => [A::BUSINESS, A::SYSTEM],
            S::REFUNDED => [A::SYSTEM],
        ],
        S::DELIVERED => [S::REFUNDED => [A::SYSTEM]],
        S::COMPLETED => [S::REFUNDED => [A::SYSTEM]],
        S::CANCELLED => [S::REFUNDED => [A::SYSTEM]],
        S::EXPIRED => [S::REFUNDED => [A::SYSTEM]],
        S::REFUNDED => [],
    ];

    /**
     * The order behind a paid reservation has no fulfilment steps of its own.
     * It is cancelled or completed by whoever moved the reservation.
     */
    private const RESERVATION = [
        S::AWAITING_PAYMENT => [
            S::PAID => [A::SYSTEM],
            S::CANCELLED => [A::CUSTOMER, A::BUSINESS, A::SYSTEM],
            S::EXPIRED => [A::SYSTEM],
        ],
        S::PAID => [
            S::COMPLETED => [A::BUSINESS],
            S::CANCELLED => [A::CUSTOMER, A::BUSINESS, A::SYSTEM],
            S::REFUNDED => [A::SYSTEM],
        ],
        S::COMPLETED => [S::REFUNDED => [A::SYSTEM]],
        S::CANCELLED => [S::REFUNDED => [A::SYSTEM]],
        S::EXPIRED => [S::REFUNDED => [A::SYSTEM]],
        S::REFUNDED => [],
    ];

    /** Steps that exist for one fulfilment type only. */
    private const FULFILMENT_ONLY = [
        S::OUT_FOR_DELIVERY => FulfilmentType::DELIVERY,
        S::DELIVERED => FulfilmentType::DELIVERY,
        S::READY => FulfilmentType::PICKUP,
        S::COMPLETED => FulfilmentType::PICKUP,
    ];

    public static function allows(string $kind, string $from, string $to, string $actor): bool
    {
        return in_array($actor, self::table($kind)[$from][$to] ?? [], true);
    }

    /** False when the step belongs to the other fulfilment type (delivery vs pickup). */
    public static function fitsFulfilment(string $kind, ?string $fulfilment, string $to): bool
    {
        if ($kind !== OrderKind::ORDER || ! isset(self::FULFILMENT_ONLY[$to])) {
            return true;
        }

        return self::FULFILMENT_ONLY[$to] === $fulfilment;
    }

    /**
     * Where this actor may move the order now.
     *
     * @return list<string>
     */
    public static function next(string $kind, ?string $fulfilment, string $from, string $actor): array
    {
        $next = [];
        foreach (self::table($kind)[$from] ?? [] as $to => $actors) {
            if (in_array($actor, $actors, true) && self::fitsFulfilment($kind, $fulfilment, $to)) {
                $next[] = $to;
            }
        }

        return $next;
    }

    /**
     * A business cancelling a paid order must give the money back, except from
     * these: a pickup nobody collected (`ready`) or a delivery that failed at
     * the door (`out_for_delivery`). Anywhere else `refund: false` is refused
     * with REFUND_REQUIRED.
     *
     * @return list<string>
     */
    public static function businessMayKeepPayment(): array
    {
        return [S::READY, S::OUT_FOR_DELIVERY];
    }

    /**
     * Statuses a business owner can ask for on an ordinary order.
     *
     * @return list<string>
     */
    public static function businessTargets(): array
    {
        return [
            S::RECEIVED, S::PREPARING, S::OUT_FOR_DELIVERY, S::READY,
            S::DELIVERED, S::COMPLETED, S::CANCELLED,
        ];
    }

    /**
     * @return array<string, array<string, list<string>>>
     */
    private static function table(string $kind): array
    {
        return $kind === OrderKind::RESERVATION ? self::RESERVATION : self::ORDER;
    }
}
