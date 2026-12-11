<?php

namespace App\Support;

/** Reservation states (3-10). Moves between them: ReservationTransitions. */
final class ReservationStatus
{
    public const REQUESTED = 'requested';
    public const CONFIRMED = 'confirmed';
    public const DECLINED = 'declined';
    public const COMPLETED = 'completed';
    public const NO_SHOW = 'no_show';
    public const CANCELLED = 'cancelled';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::REQUESTED, self::CONFIRMED, self::DECLINED,
            self::COMPLETED, self::NO_SHOW, self::CANCELLED,
        ];
    }

    /**
     * States that hold a slot.
     *
     * @return list<string>
     */
    public static function holdingSlot(): array
    {
        return [self::REQUESTED, self::CONFIRMED];
    }

    /**
     * The list filters of the order screens (3-12): `group` on the reservation
     * list routes. Every status is in exactly one group.
     *
     * @return array<string, list<string>>
     */
    public static function listGroups(): array
    {
        return [
            'active' => [self::REQUESTED, self::CONFIRMED],
            'done' => [self::COMPLETED, self::NO_SHOW],
            'cancelled' => [self::DECLINED, self::CANCELLED],
        ];
    }
}
