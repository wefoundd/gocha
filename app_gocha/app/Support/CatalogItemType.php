<?php

namespace App\Support;

/** Catalog item kinds (3-09). A service has a duration for reservations (3-10). */
final class CatalogItemType
{
    public const PRODUCT = 'product';
    public const SERVICE = 'service';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [self::PRODUCT, self::SERVICE];
    }
}
