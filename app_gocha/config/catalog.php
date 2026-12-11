<?php

/*
 * Business catalog (3-09). Design: docs/design/catalog.md.
 *
 * Money is always an integer count of the currency's minor unit (cents for
 * USD, yen for JPY). `currencies` maps each accepted ISO 4217 code to its
 * number of decimals, so the app converts "12.50" to 1250 and "1200" yen to
 * 1200. Only 0- and 2-decimal currencies are listed: 3-decimal currencies
 * (KWD, BHD, ...) have extra Stripe rounding rules and wait for Q13.
 */
return [
    'currencies' => [
        'USD' => 2,
        'EUR' => 2,
        'GBP' => 2,
        'ILS' => 2,
        'CAD' => 2,
        'AUD' => 2,
        'NZD' => 2,
        'CHF' => 2,
        'SEK' => 2,
        'NOK' => 2,
        'DKK' => 2,
        'PLN' => 2,
        'CZK' => 2,
        'RON' => 2,
        'AED' => 2,
        'SAR' => 2,
        'QAR' => 2,
        'EGP' => 2,
        'MAD' => 2,
        'TRY' => 2,
        'RUB' => 2,
        'BRL' => 2,
        'MXN' => 2,
        'INR' => 2,
        'CNY' => 2,
        'HKD' => 2,
        'SGD' => 2,
        'ZAR' => 2,
        'JPY' => 0,
        'KRW' => 0,
        'CLP' => 0,
        'VND' => 0,
        'ISK' => 0,
    ],

    'limits' => [
        // Items per business, soft-deleted ones not counted.
        'max_items' => (int) env('GOCHA_CATALOG_MAX_ITEMS', 500),
        // Largest price or option delta in minor units (999,999.99 in a
        // 2-decimal currency, 99,999,999 yen).
        'max_price_minor' => 99_999_999,
        'max_stock' => 1_000_000,
        'min_duration_minutes' => 5,
        'max_duration_minutes' => 1440,
        'max_option_groups' => 10,
        'max_option_values' => 30,
        'name_max' => 120,
        'description_max' => 1000,
        'option_name_max' => 60,
        'photo_max_kb' => 4096,
    ],
];
