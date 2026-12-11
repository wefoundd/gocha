<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentException;
use App\Models\BusinessListing;
use App\Models\BusinessStripeAccount;
use App\Models\StripePayout;
use App\Support\BusinessListingStatus;
use App\Support\PaymentAccountStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * A business's Stripe connected account (3-14, design section 1): create it
 * once, hand out Stripe-hosted onboarding links, and keep the cached status
 * equal to what Stripe says. `sync` always reads the account from Stripe; it
 * never trusts a webhook's copy, so an old event cannot undo a newer state.
 */
class PaymentAccountService
{
    public function __construct(private readonly StripeGateway $stripe) {}

    public function find(BusinessListing $business): ?BusinessStripeAccount
    {
        return BusinessStripeAccount::query()->where('business_listing_id', $business->id)->first();
    }

    /**
     * The business's account, created at Stripe on the first call. Safe to
     * call twice at once: Stripe returns the same account for the same
     * idempotency key, and the unique index keeps one row.
     */
    public function ensureAccount(BusinessListing $business): BusinessStripeAccount
    {
        if ($business->status !== BusinessListingStatus::APPROVED) {
            throw new PaymentException('BUSINESS_NOT_APPROVED', 'Payments can be set up once the business is approved.', 409);
        }

        $country = strtoupper((string) config('payments.default_country'));
        if (! in_array($country, (array) config('payments.countries'), true)) {
            throw new PaymentException('COUNTRY_NOT_SUPPORTED', 'Payments are not available in this country yet.', 409);
        }

        $existing = $this->find($business);
        if ($existing && $existing->disconnected_at === null) {
            return $existing;
        }

        // A business that removed Gocha in its Stripe Dashboard starts again
        // with a new account: the old one is out of reach.
        $generation = $existing ? $existing->generation + 1 : 0;
        $accountId = $this->guard(fn () => $this->stripe->createAccount([
            'country' => $country,
            'currency' => strtoupper((string) config('payments.default_currency')),
            'email' => $business->owner?->email,
            'name' => (string) $business->name,
            'url' => $business->website ?: null,
            'businessId' => (int) $business->id,
        ], 'gocha:acct:'.$business->id.($generation > 0 ? ':'.$generation : '')));

        $fresh = [
            'stripe_account_id' => $accountId,
            'generation' => $generation,
            'country' => $country,
            'default_currency' => strtoupper((string) config('payments.default_currency')),
            'charges_enabled' => false,
            'payouts_enabled' => false,
            'details_submitted' => false,
            'requirements' => null,
            'disabled_reason' => null,
            'current_deadline' => null,
            'livemode' => Payments::livemode(),
            'payment_domain_registered_at' => null,
            'disconnected_at' => null,
            'synced_at' => null,
        ];

        if ($existing) {
            $existing->forceFill($fresh)->save();
            $account = $existing;
        } else {
            try {
                $account = BusinessStripeAccount::query()->create(['business_listing_id' => $business->id, ...$fresh]);
            } catch (UniqueConstraintViolationException) {
                return BusinessStripeAccount::query()->where('business_listing_id', $business->id)->firstOrFail();
            }
        }

        Log::info('gocha.payments.account_created', [
            'business_id' => $business->id,
            'stripe_account_id' => $accountId,
        ]);

        return $account;
    }

    /**
     * A single-use Stripe-hosted onboarding link for the system browser. One
     * per tap; never stored, logged or sent in a message.
     *
     * The refresh URL handed to Stripe makes a new onboarding link without a
     * session, so it is a bearer credential: it carries a nonce that works
     * once, for `refresh_valid_minutes` (15), and only for the newest link
     * (only its hash is stored; a new link replaces it). After that it
     * answers 410 and the owner starts again from the app.
     *
     * @return array{url: string, expiresAt: ?string}
     */
    public function onboardingLink(BusinessListing $business): array
    {
        $account = $this->ensureAccount($business);
        $returnUntil = now()->addHours((int) config('payments.onboarding.link_valid_hours', 24));
        $refreshUntil = now()->addMinutes((int) config('payments.onboarding.refresh_valid_minutes', 15));

        $nonce = Str::random(48);
        $account->forceFill([
            'onboarding_refresh_hash' => hash('sha256', $nonce),
            'onboarding_refresh_expires_at' => $refreshUntil,
        ])->save();

        $link = $this->guard(fn () => $this->stripe->createAccountLink(
            (string) $account->stripe_account_id,
            URL::temporarySignedRoute('payments.onboarding.refresh', $refreshUntil, ['businessListing' => $business->id, 'nonce' => $nonce]),
            URL::temporarySignedRoute('payments.onboarding.return', $returnUntil, ['businessListing' => $business->id]),
        ));

        return [
            'url' => $link['url'],
            'expiresAt' => $link['expires_at'] ? CarbonImmutable::createFromTimestampUTC($link['expires_at'])->toIso8601String() : null,
        ];
    }

    /**
     * Use up a refresh URL's nonce. True once, for the newest link and before
     * it expires; one atomic update, so two loads of the same URL cannot both
     * pass.
     */
    public function consumeRefreshNonce(BusinessListing $business, string $nonce): bool
    {
        if ($nonce === '') {
            return false;
        }

        return BusinessStripeAccount::query()
            ->where('business_listing_id', $business->id)
            ->where('onboarding_refresh_hash', hash('sha256', $nonce))
            ->where('onboarding_refresh_expires_at', '>', now())
            ->update([
                'onboarding_refresh_hash' => null,
                'onboarding_refresh_expires_at' => null,
                'updated_at' => now(),
            ]) === 1;
    }

    /** Re-read one account from Stripe and store what it says now. */
    public function sync(BusinessStripeAccount $account): BusinessStripeAccount
    {
        try {
            $remote = $this->stripe->retrieveAccount((string) $account->stripe_account_id);
        } catch (StripeGatewayException $e) {
            // Stripe refuses us this account: the business disconnected Gocha.
            if ($e->accessRevoked()) {
                return $this->markDisconnected($account);
            }
            // Our own key or permissions (401, an expired key, another 403):
            // the account is fine and stays as it is. Ops must fix the key.
            $e->alertIfPlatformAuth('account_sync', ['stripe_account_id' => $account->stripe_account_id]);
            throw $e;
        }

        $requirements = (array) ($remote['requirements'] ?? []);
        $deadline = $requirements['current_deadline'] ?? null;

        $account->forceFill([
            'charges_enabled' => (bool) $remote['charges_enabled'],
            'payouts_enabled' => (bool) $remote['payouts_enabled'],
            'details_submitted' => (bool) $remote['details_submitted'],
            'country' => $remote['country'] ?: $account->country,
            'default_currency' => $remote['default_currency'] ?: $account->default_currency,
            'requirements' => [
                'currently_due' => array_values((array) ($requirements['currently_due'] ?? [])),
                'past_due' => array_values((array) ($requirements['past_due'] ?? [])),
                'pending_verification' => array_values((array) ($requirements['pending_verification'] ?? [])),
            ],
            'disabled_reason' => isset($requirements['disabled_reason']) ? substr((string) $requirements['disabled_reason'], 0, 96) : null,
            'current_deadline' => $deadline ? CarbonImmutable::createFromTimestampUTC((int) $deadline) : null,
            'disconnected_at' => null,
            'synced_at' => now(),
        ])->save();

        $this->registerPaymentDomain($account);

        return $account;
    }

    /** The account by its Stripe id, synced; NULL when it is not one of ours. */
    public function syncByStripeId(string $stripeAccountId): ?BusinessStripeAccount
    {
        $account = BusinessStripeAccount::query()->where('stripe_account_id', $stripeAccountId)->first();

        return $account ? $this->sync($account) : null;
    }

    public function markDisconnected(BusinessStripeAccount $account): BusinessStripeAccount
    {
        if ($account->disconnected_at === null) {
            $account->forceFill([
                'charges_enabled' => false,
                'payouts_enabled' => false,
                'disconnected_at' => now(),
                'synced_at' => now(),
            ])->save();

            Log::warning('gocha.payments.account_disconnected', [
                'business_id' => $account->business_listing_id,
                'stripe_account_id' => $account->stripe_account_id,
            ]);
        }

        return $account;
    }

    /**
     * What the owner's payments screen shows. `$refresh` re-reads the account
     * from Stripe first; the balance is always read live and never stored.
     *
     * @return array<string, mixed>
     */
    public function ownerPayload(BusinessListing $business, bool $refresh = false): array
    {
        $account = $this->find($business);
        if (! $account) {
            return [
                'status' => PaymentAccountStatus::NOT_STARTED,
                'canTakePayments' => false,
                'balance' => null,
                'dashboardUrl' => null,
            ];
        }

        if ($refresh && $account->disconnected_at === null) {
            $account = $this->guard(fn () => $this->sync($account));
        }

        $balance = null;
        if ($account->disconnected_at === null && $account->details_submitted) {
            try {
                $balance = $this->stripe->retrieveBalance((string) $account->stripe_account_id);
            } catch (Throwable $e) {
                // The balance is a convenience; the status is the answer.
                Log::notice('gocha.payments.balance_unavailable', [
                    'business_id' => $business->id,
                    'error' => $e instanceof StripeGatewayException ? $e->getMessage() : $e::class,
                ]);
            }
        }

        return [
            ...$account->toOwnerPayload(),
            'balance' => $balance,
            'dashboardUrl' => (string) config('payments.onboarding.dashboard_url'),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function payouts(BusinessListing $business, int $limit = 30): array
    {
        $account = $this->find($business);
        if (! $account) {
            return [];
        }

        return StripePayout::query()
            ->where('stripe_account_id', $account->stripe_account_id)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (StripePayout $payout) => $payout->toPayload())
            ->all();
    }

    /**
     * Apple Pay and Google Pay on the web need the app's domain registered on
     * each connected account (design section 8). Once, when the account can
     * first charge. A failure only means no wallet buttons on the web.
     */
    private function registerPaymentDomain(BusinessStripeAccount $account): void
    {
        $domain = (string) config('payments.payment_method_domain');
        if ($domain === '' || ! $account->charges_enabled || $account->payment_domain_registered_at !== null) {
            return;
        }

        try {
            $this->stripe->registerPaymentMethodDomain((string) $account->stripe_account_id, $domain);
            $account->forceFill(['payment_domain_registered_at' => now()])->save();
        } catch (Throwable $e) {
            Log::notice('gocha.payments.domain_not_registered', [
                'stripe_account_id' => $account->stripe_account_id,
                'error' => $e instanceof StripeGatewayException ? $e->getMessage() : $e::class,
            ]);
        }
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $call
     * @return T
     */
    private function guard(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (StripeGatewayException $e) {
            Log::warning('gocha.payments.stripe_error', ['where' => 'account', 'error' => $e->getMessage()]);

            throw PaymentException::provider();
        }
    }
}
