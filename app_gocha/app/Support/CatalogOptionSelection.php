<?php

namespace App\Support;

/** How many values a customer may pick in one option group (3-09). */
final class CatalogOptionSelection
{
    public const SINGLE = 'single';
    public const MULTI = 'multi';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [self::SINGLE, self::MULTI];
    }
}
