<?php

/*
 * Payments with Stripe Connect (3-14). Design: docs/design/payments-stripe.md.
 *
 * Secrets come from the environment only (Infisical project `gocha`), one set
 * per environment, test keys outside production:
 *   STRIPE_SECRET_KEY, STRIPE_PUBLISHABLE_KEY,
 *   STRIPE_WEBHOOK_SECRET_CONNECT, STRIPE_WEBHOOK_SECRET_PLATFORM.
 * Not secret: APPLE_PAY_MERCHANT_ID.
 */
return [
    // The kill switch is `orders.payments_enabled` (GOCHA_PAYMENTS_ENABLED,
    // added in 3-11; one flag for the card's Pay button and everything here).
    // Read it through Services\Payments\Payments::enabled(). Off: no new
    // payment can start, no business can onboard, priced orders are not gated
    // and carry no fee (as before 3-14). The webhooks still verify and record,
    // and money already taken is still refunded, so switching off never
    // strands a customer's payment.

    // A second lever for an incident: true stops the automatic refund job
    // (requested refunds wait and are picked up when it is false again).
    'refunds_paused' => (bool) env('GOCHA_PAYMENTS_REFUNDS_PAUSED', false),

    'stripe' => [
        'secret_key' => env('STRIPE_SECRET_KEY'),
        'publishable_key' => env('STRIPE_PUBLISHABLE_KEY'),
        'webhook_secret_connect' => env('STRIPE_WEBHOOK_SECRET_CONNECT'),
        'webhook_secret_platform' => env('STRIPE_WEBHOOK_SECRET_PLATFORM'),
        // Pinned to the API version stripe/stripe-php 23.1 was built for. Both
        // webhook endpoints must be created with this version in Stripe.
        'api_version' => '2026-11-18.endive',
        // How connected accounts are created (design 1.2): `v2` (Accounts v2,
        // Stripe's recommendation) or `v1` (controller properties, the
        // fallback). Reads always use v1. Not proven against Stripe yet: decide
        // with a test-mode account before go-live.
        'account_api' => env('STRIPE_ACCOUNT_API', 'v2'),
        // Live or test. NULL: taken from the secret key (`sk_live_` / `rk_live_`).
        // Webhook events of the other mode are ignored.
        'livemode' => env('STRIPE_LIVEMODE'),
        'webhook_tolerance_seconds' => 300,
        'timeout_seconds' => 20,
        'max_network_retries' => 2,
    ],

    // Gocha's fee in basis points (100 = 1%). The current value is the newest
    // row of `platform_fee_settings`; this is what applies before any row exists.
    'default_fee_bps' => 100,
    'max_fee_bps' => 1000,
    // PLAN Q9: Gocha returns its fee, in proportion, when an order is refunded.
    'default_refund_returns_fee' => true,

    // PLAN Q13, not answered: one country and one currency at launch. Listings
    // have no country column, so every connected account is created here.
    'default_country' => env('GOCHA_PAYMENTS_COUNTRY', 'US'),
    'countries' => ['US'],
    'default_currency' => env('GOCHA_PAYMENTS_CURRENCY', 'USD'),
    // Currencies a paid order may use. Each must also have a usable rule below
    // and be the connected account's default currency.
    'enabled_currencies' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('GOCHA_PAYMENTS_CURRENCIES', 'USD')),
    ))),

    /*
     * One rule per currency of config/catalog.php (a test checks none is
     * missing). `stripe`: how Stripe counts the amount: `two_decimal`,
     * `zero_decimal`, or `blocked` (needs work first: design 2.4).
     * `min_charge_minor`: Stripe's minimum charge; NULL = not looked up, so
     * the currency cannot be used for paid orders.
     */
    'currencies' => [
        'USD' => ['stripe' => 'two_decimal', 'min_charge_minor' => 50],
        'EUR' => ['stripe' => 'two_decimal', 'min_charge_minor' => 50],
        'GBP' => ['stripe' => 'two_decimal', 'min_charge_minor' => 30],
        'CAD' => ['stripe' => 'two_decimal', 'min_charge_minor' => 50],
        'AUD' => ['stripe' => 'two_decimal', 'min_charge_minor' => 50],
        'AED' => ['stripe' => 'two_decimal', 'min_charge_minor' => 200],
        'SGD' => ['stripe' => 'two_decimal', 'min_charge_minor' => 50],
        'MXN' => ['stripe' => 'two_decimal', 'min_charge_minor' => 1000],
        'JPY' => ['stripe' => 'zero_decimal', 'min_charge_minor' => 50],
        // Minimum not looked up yet (design 2.5 lists only the ones above).
        'ILS' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'NZD' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'CHF' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'SEK' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'NOK' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'DKK' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'PLN' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'CZK' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'RON' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'SAR' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'QAR' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'EGP' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'MAD' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'TRY' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'RUB' => ['stripe' => 'blocked', 'min_charge_minor' => null],
        'BRL' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'INR' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'CNY' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'HKD' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'ZAR' => ['stripe' => 'two_decimal', 'min_charge_minor' => null],
        'KRW' => ['stripe' => 'zero_decimal', 'min_charge_minor' => null],
        'CLP' => ['stripe' => 'zero_decimal', 'min_charge_minor' => null],
        'VND' => ['stripe' => 'zero_decimal', 'min_charge_minor' => null],
        // Zero-decimal in the catalog, but Stripe wants it as two-decimal ending 00.
        'ISK' => ['stripe' => 'blocked', 'min_charge_minor' => null],
    ],

    // Starting a payment, per customer per minute.
    'start_per_minute' => 20,

    // A payment in progress at the deadline (3-D Secure, `processing`) pushes
    // the order's expiry forward by this much, up to the cap after the
    // PaymentIntent was created (design 2.6).
    'extend_minutes' => 5,
    'max_extension_minutes' => 30,

    'refunds' => [
        // Automatic refund attempts that Stripe refused, per order, before the
        // job stops and leaves a reconciliation issue for a person.
        'max_failed_attempts' => 5,
    ],

    'webhooks' => [
        // `gocha:payments-events-replay`: attempts (Stripe deliveries and
        // replays together) before an event is left for a person and logged
        // with STRIPE_WEBHOOK_REPLAY_EXHAUSTED. Backoff 5, 10, 20, ... minutes.
        'replay_max_attempts' => 8,
    ],

    'reconcile' => [
        // Previous whole UTC days checked by `gocha:payments-reconcile`.
        'window_days' => 3,
    ],

    'onboarding' => [
        // Where the owner lands after Stripe's hosted onboarding. The server
        // re-reads the account first; arriving here proves nothing.
        'app_return_url' => env('GOCHA_PAYMENTS_RETURN_URL', 'https://app.gocha.ai/'),
        // How long the signed return link given to Stripe stays valid. It
        // only re-reads the account and sends the owner back to the app.
        'link_valid_hours' => 24,
        // The refresh link makes a new onboarding link, so it is single use
        // and short lived (a nonce, consumed on use; 410 after).
        'refresh_valid_minutes' => 15,
        'dashboard_url' => 'https://dashboard.stripe.com/',
    ],

    // Apple Pay and Google Pay on the web need the domain registered on every
    // connected account (design 8). Empty: not registered.
    'payment_method_domain' => env('GOCHA_PAYMENTS_DOMAIN', 'app.gocha.ai'),
    'apple_pay_merchant_id' => env('APPLE_PAY_MERCHANT_ID'),
];
