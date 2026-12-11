<?php

namespace App\Models;

use App\Services\Payments\Payments;
use App\Support\PaymentAccountStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A business's Stripe connected account (3-14, design section 1). A cache of
 * what Stripe said at `synced_at`; PaymentAccountService::sync refreshes it
 * from Stripe and is the only writer.
 */
class BusinessStripeAccount extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['onboarding_refresh_hash'];

    protected $casts = [
        'generation' => 'integer',
        'charges_enabled' => 'boolean',
        'payouts_enabled' => 'boolean',
        'details_submitted' => 'boolean',
        'requirements' => 'array',
        'livemode' => 'boolean',
        'current_deadline' => 'datetime',
        'payment_domain_registered_at' => 'datetime',
        'disconnected_at' => 'datetime',
        'synced_at' => 'datetime',
        'onboarding_refresh_expires_at' => 'datetime',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(BusinessListing::class, 'business_listing_id');
    }

    /** The one gate for paid orders: Stripe says the account can charge, in this server's mode. */
    public function canCharge(): bool
    {
        return $this->charges_enabled
            && $this->disconnected_at === null
            && $this->livemode === Payments::livemode();
    }

    /**
     * @return list<string>
     */
    public function due(string $key): array
    {
        return array_values(array_filter((array) (($this->requirements ?? [])[$key] ?? []), 'is_string'));
    }

    public function status(): string
    {
        if ($this->disconnected_at !== null) {
            return PaymentAccountStatus::DISCONNECTED;
        }

        $currentlyDue = $this->due('currently_due');
        if ($this->charges_enabled) {
            return $currentlyDue === [] ? PaymentAccountStatus::ACTIVE : PaymentAccountStatus::ACTION_NEEDED;
        }
        // A new account already carries a disabled reason; until the owner has
        // sent everything it is simply not finished.
        if (! $this->details_submitted || $currentlyDue !== []) {
            return PaymentAccountStatus::INCOMPLETE;
        }
        if ($this->due('pending_verification') !== []) {
            return PaymentAccountStatus::PENDING_VERIFICATION;
        }

        return PaymentAccountStatus::RESTRICTED;
    }

    /**
     * For the owner. Requirement names are Stripe's field codes, not personal data.
     *
     * @return array<string, mixed>
     */
    public function toOwnerPayload(): array
    {
        return [
            'status' => $this->status(),
            'canTakePayments' => $this->canCharge(),
            'chargesEnabled' => $this->charges_enabled,
            'payoutsEnabled' => $this->payouts_enabled,
            'detailsSubmitted' => $this->details_submitted,
            'country' => $this->country,
            'currency' => $this->default_currency,
            'requirements' => [
                'currentlyDue' => $this->due('currently_due'),
                'pastDue' => $this->due('past_due'),
                'pendingVerification' => $this->due('pending_verification'),
                'disabledReason' => $this->disabled_reason,
                'deadline' => $this->current_deadline?->toIso8601String(),
            ],
            'syncedAt' => $this->synced_at?->toIso8601String(),
        ];
    }
}
