<?php

namespace App\Services\Payments;

use App\Support\CatalogCurrency;

/** Small config readers shared by the payment code (3-14, config/payments.php). */
final class Payments
{
    /** The kill switch, `GOCHA_PAYMENTS_ENABLED`. */
    public static function enabled(): bool
    {
        return (bool) config('orders.payments_enabled');
    }

    /** Whether the Stripe secret key is set at all: without it nothing can call Stripe. */
    public static function configured(): bool
    {
        return (string) config('payments.stripe.secret_key') !== '';
    }

    /** Live or test mode, from config or from the secret key's prefix. */
    public static function livemode(): bool
    {
        $explicit = config('payments.stripe.livemode');
        if ($explicit !== null && $explicit !== '') {
            return filter_var($explicit, FILTER_VALIDATE_BOOLEAN);
        }

        return str_contains((string) config('payments.stripe.secret_key'), '_live_');
    }

    /**
     * Stripe's minimum charge when the currency may be used for paid orders,
     * else NULL: not enabled, no rule, a blocked rule, no minimum on file, or
     * decimals that differ from the catalog's.
     */
    public static function minimumCharge(string $currency): ?int
    {
        $currency = strtoupper($currency);
        $rule = config('payments.currencies.'.$currency);

        if (
            ! is_array($rule)
            || ! in_array($currency, (array) config('payments.enabled_currencies'), true)
            || ! CatalogCurrency::isSupported($currency)
            || ($rule['min_charge_minor'] ?? null) === null
        ) {
            return null;
        }

        $decimals = match ($rule['stripe'] ?? null) {
            'two_decimal' => 2,
            'zero_decimal' => 0,
            default => null,
        };
        if ($decimals === null || $decimals !== CatalogCurrency::decimals($currency)) {
            return null;
        }

        return (int) $rule['min_charge_minor'];
    }
}
