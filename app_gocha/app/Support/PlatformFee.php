<?php

namespace App\Support;

/**
 * Gocha's fee on an order (3-14, docs/design/payments-stripe.md section 2.3).
 * Integers only: basis points on minor units, rounded half up. The same
 * formula for two-decimal and zero-decimal currencies.
 */
final class PlatformFee
{
    /**
     * The fee for a total, in minor units. Stripe requires the fee to be less
     * than the charge, so it is clamped to `total - 1`; a result of 0 is sent
     * to Stripe as no fee at all.
     */
    public static function forTotal(int $totalMinor, int $feeBps): int
    {
        if ($totalMinor <= 0 || $feeBps <= 0) {
            return 0;
        }

        $fee = intdiv($totalMinor * $feeBps + 5000, 10000);

        return max(0, min($fee, $totalMinor - 1));
    }

    /** "1.00%" from basis points, for the admin pages. */
    public static function percent(int $feeBps): string
    {
        return number_format($feeBps / 100, 2).'%';
    }
}
