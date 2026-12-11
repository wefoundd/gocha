<?php

namespace App\Admin\Pages;

use App\Support\CatalogCurrency;

/** Display only: integer minor units as "12.50 USD". Never used for arithmetic. */
final class Money
{
    public static function format(?int $minor, ?string $currency): string
    {
        if ($minor === null) {
            return '—';
        }

        $code = strtoupper((string) $currency);
        $decimals = CatalogCurrency::decimals($code);
        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);
        $value = $decimals > 0
            ? intdiv($abs, 10 ** $decimals).'.'.str_pad((string) ($abs % (10 ** $decimals)), $decimals, '0', STR_PAD_LEFT)
            : (string) $abs;

        return $sign.self::group($value).' '.$code;
    }

    private static function group(string $value): string
    {
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, null);
        $whole = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);

        return $fraction === null ? $whole : $whole.'.'.$fraction;
    }
}
