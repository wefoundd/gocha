<?php

namespace App\Support;

/**
 * Checks for a business's public phone and email (3-05). Used for owner
 * input and for AI draft output alike; a value that fails is refused or
 * dropped, never rewritten.
 */
final class BusinessContact
{
    /** Digits, spaces, dashes, dots and brackets, optional leading +, 6 to 15 digits (E.164 length). */
    public static function isPhone(mixed $value, int $maxLength = 32): bool
    {
        if (! is_string($value) || $value === '' || strlen($value) > $maxLength) {
            return false;
        }
        if (preg_match('/^\+?[0-9(][0-9 ().\-]*[0-9]$/', $value) !== 1) {
            return false;
        }
        $digits = strlen((string) preg_replace('/\D/', '', $value));

        return $digits >= 6 && $digits <= 15;
    }

    public static function isEmail(mixed $value, int $maxLength = 254): bool
    {
        if (! is_string($value) || $value === '' || strlen($value) > $maxLength) {
            return false;
        }

        // ASCII addresses only: filter_var refuses spaces, quotes tricks and
        // missing parts; a host needs a dot.
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false
            && preg_match('/@[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)+$/', $value) === 1;
    }
}
