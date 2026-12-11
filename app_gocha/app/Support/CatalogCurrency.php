<?php

namespace App\Support;

/**
 * Accepted catalog currencies and their minor-unit decimals
 * (config/catalog.php). Money is always integer minor units.
 */
final class CatalogCurrency
{
    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_keys(config('catalog.currencies', []));
    }

    public static function isSupported(string $code): bool
    {
        return array_key_exists($code, config('catalog.currencies', []));
    }

    /** Decimals of the minor unit: 2 for USD (cents), 0 for JPY. */
    public static function decimals(string $code): int
    {
        return (int) (config('catalog.currencies', [])[$code] ?? 2);
    }
}
