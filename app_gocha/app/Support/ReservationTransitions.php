<?php

namespace App\Support;

use App\Support\OrderActor as A;
use App\Support\ReservationStatus as S;

/**
 * The reservation state machine (3-10, docs/design/orders.md). CommerceService
 * is the only caller; nothing else writes `reservations.status`.
 *
 * System moves: `requested → cancelled` when the linked payment expired or the
 * business never answered before the start time, and `requested` or
 * `confirmed` → `cancelled` when the business's owner or the customer deletes
 * their account.
 */
final class ReservationTransitions
{
    /** from => to => actors. */
    private const TABLE = [
        S::REQUESTED => [
            S::CONFIRMED => [A::BUSINESS],
            S::DECLINED => [A::BUSINESS],
            S::CANCELLED => [A::CUSTOMER, A::SYSTEM],
        ],
        S::CONFIRMED => [
            S::COMPLETED => [A::BUSINESS],
            S::NO_SHOW => [A::BUSINESS],
            S::CANCELLED => [A::CUSTOMER, A::BUSINESS, A::SYSTEM],
        ],
        S::DECLINED => [],
        S::COMPLETED => [],
        S::NO_SHOW => [],
        S::CANCELLED => [],
    ];

    public static function allows(string $from, string $to, string $actor): bool
    {
        return in_array($actor, self::TABLE[$from][$to] ?? [], true);
    }

    /**
     * @return list<string>
     */
    public static function next(string $from, string $actor): array
    {
        $next = [];
        foreach (self::TABLE[$from] ?? [] as $to => $actors) {
            if (in_array($actor, $actors, true)) {
                $next[] = $to;
            }
        }

        return $next;
    }

    /**
     * @return list<string>
     */
    public static function businessTargets(): array
    {
        return [S::CONFIRMED, S::DECLINED, S::COMPLETED, S::NO_SHOW, S::CANCELLED];
    }
}
