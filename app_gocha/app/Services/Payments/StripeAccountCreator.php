<?php

namespace App\Services\Payments;

use Stripe\StripeClient;

/**
 * The one place that knows HOW a connected account and its onboarding link
 * are created (design section 1.2), so the choice is one file:
 *
 *  - `v2`: Accounts v2 (`POST /v2/core/accounts`), what Stripe recommends for
 *    new platforms. Default.
 *  - `v1`: `POST /v1/accounts` with controller properties, the fallback.
 *
 * Both make the same account: full Stripe Dashboard, Stripe collects its fees
 * from the business and carries losses, Stripe collects identity documents.
 * Those properties cannot be changed after creation. Everything after
 * creation (status reads, charges, refunds) uses v1 with the account id.
 *
 * NOT CONFIRMED: no Stripe call has been made with either path. Prove one in
 * test mode before go-live (design section 14, item 1) and set
 * `STRIPE_ACCOUNT_API` accordingly.
 */
class StripeAccountCreator
{
    public const V1 = 'v1';
    public const V2 = 'v2';

    public function __construct(private readonly StripeClient $client, private readonly string $api) {}

    /**
     * @param  array{country: string, currency: string, email: ?string, name: string, url: ?string, businessId: int}  $profile
     */
    public function create(array $profile, string $idempotencyKey): string
    {
        $opts = ['idempotency_key' => $idempotencyKey];
        $metadata = ['gocha_business_id' => (string) $profile['businessId']];

        if ($this->api === self::V1) {
            $account = $this->client->accounts->create(array_filter([
                'controller' => [
                    'fees' => ['payer' => 'account'],
                    'losses' => ['payments' => 'stripe'],
                    'stripe_dashboard' => ['type' => 'full'],
                    'requirement_collection' => 'stripe',
                ],
                'country' => $profile['country'],
                'default_currency' => strtolower($profile['currency']),
                'email' => $profile['email'],
                'business_profile' => array_filter(['name' => $profile['name'], 'url' => $profile['url']]),
                'capabilities' => ['card_payments' => ['requested' => true]],
                'metadata' => $metadata,
            ], fn ($value) => $value !== null && $value !== []), $opts);

            return (string) $account->id;
        }

        $account = $this->client->v2->core->accounts->create(array_filter([
            'dashboard' => 'full',
            'display_name' => $profile['name'],
            'contact_email' => $profile['email'],
            'identity' => ['country' => $profile['country']],
            'defaults' => [
                'currency' => strtolower($profile['currency']),
                'responsibilities' => ['fees_collector' => 'stripe', 'losses_collector' => 'stripe'],
            ],
            'configuration' => [
                'merchant' => ['capabilities' => ['card_payments' => ['requested' => true]]],
            ],
            'metadata' => $metadata,
        ], fn ($value) => $value !== null), $opts);

        return (string) $account->id;
    }

    /**
     * A single-use Stripe-hosted onboarding link. Never stored or logged.
     *
     * @return array{url: string, expires_at: ?int}
     */
    public function link(string $account, string $refreshUrl, string $returnUrl): array
    {
        if ($this->api === self::V1) {
            $link = $this->client->accountLinks->create([
                'account' => $account,
                'refresh_url' => $refreshUrl,
                'return_url' => $returnUrl,
                'type' => 'account_onboarding',
            ]);

            return ['url' => (string) $link->url, 'expires_at' => (int) $link->expires_at ?: null];
        }

        $link = $this->client->v2->core->accountLinks->create([
            'account' => $account,
            'use_case' => [
                'type' => 'account_onboarding',
                'account_onboarding' => ['refresh_url' => $refreshUrl, 'return_url' => $returnUrl],
            ],
        ]);
        // v2 timestamps are ISO 8601 strings.
        $expires = isset($link->expires_at) ? strtotime((string) $link->expires_at) : false;

        return ['url' => (string) $link->url, 'expires_at' => $expires ?: null];
    }
}
