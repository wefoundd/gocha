<?php

namespace App\Services\Business\Extraction;

/**
 * A price as the model copied it ("12.50", "1200") to integer minor units,
 * with string arithmetic only (no float anywhere). Anything else, a minus
 * sign, a comma, a symbol, an exponent or more decimals than the currency
 * has, gives null: the price is dropped, never guessed.
 */
final class MinorUnits
{
    public static function fromDecimal(mixed $value, int $decimals, int $max): ?int
    {
        if (! is_string($value) || $decimals < 0 || $decimals > 3) {
            return null;
        }
        $pattern = $decimals === 0 ? '/^(\d{1,12})$/' : '/^(\d{1,12})(?:\.(\d{1,'.$decimals.'}))?$/';
        if (preg_match($pattern, $value, $match) !== 1) {
            return null;
        }

        $whole = ltrim($match[1], '0');
        $fraction = str_pad($match[2] ?? '', $decimals, '0');
        $digits = ltrim($whole.$fraction, '0');
        if ($digits === '') {
            return 0;
        }
        if (strlen($digits) > strlen((string) $max)) {
            return null;
        }
        $minor = (int) $digits;

        return $minor <= $max ? $minor : null;
    }
}
