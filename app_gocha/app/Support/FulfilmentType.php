<?php

namespace App\Support;

final class FulfilmentType
{
    public const DELIVERY = 'delivery';
    public const PICKUP = 'pickup';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [self::DELIVERY, self::PICKUP];
    }
}
