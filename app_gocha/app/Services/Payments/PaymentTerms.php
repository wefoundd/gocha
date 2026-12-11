<?php

namespace App\Services\Payments;

use App\Exceptions\OrderException;
use App\Exceptions\PaymentException;
use App\Models\BusinessListing;
use App\Models\BusinessStripeAccount;
use App\Support\PlatformFee;

/**
 * The payment terms copied onto an order when it is created (3-14, design
 * sections 1.4, 2.3, 2.5): which Stripe account will be charged, Gocha's fee
 * and the Q9 refund rule. Also the gate: a priced order is refused unless
 * Stripe says the business can charge.
 *
 * Called by CommerceService inside its create transaction, after the locks.
 * It only reads. It makes no Stripe call.
 */
class PaymentTerms
{
    public function __construct(private readonly PlatformFeeSettings $fees) {}

    /**
     * NULL when there is nothing to pay or payments are switched off (the
     * order is then created as before 3-14, with no fee and no gate).
     *
     * @return array{stripe_account_id: string, fee_bps: int, fee_minor: int, fee_refundable: bool}|null
     *
     * @throws OrderException PAYMENTS_UNAVAILABLE (409), BELOW_MINIMUM (422)
     */
    public function forNewOrder(BusinessListing $business, string $currency, int $totalMinor): ?array
    {
        if ($totalMinor <= 0 || ! Payments::enabled()) {
            return null;
        }

        $account = $this->chargeableAccount((int) $business->id, $currency);

        $minimum = Payments::minimumCharge($currency);
        if ($totalMinor < $minimum) {
            throw new OrderException(
                'BELOW_MINIMUM',
                'This order is below the smallest amount that can be paid by card.',
                422,
                ['minimumMinor' => $minimum, 'currency' => strtoupper($currency)],
            );
        }

        $setting = $this->fees->current();

        return [
            'stripe_account_id' => (string) $account->stripe_account_id,
            'fee_bps' => $setting['feeBps'],
            'fee_minor' => PlatformFee::forTotal($totalMinor, $setting['feeBps']),
            'fee_refundable' => $setting['refundReturnsFee'],
        ];
    }

    /**
     * The business's account, if a paid order in this currency may be charged
     * to it now.
     *
     * @throws PaymentException PAYMENTS_UNAVAILABLE
     */
    public function chargeableAccount(int $businessId, string $currency): BusinessStripeAccount
    {
        $account = BusinessStripeAccount::query()->where('business_listing_id', $businessId)->first();

        if (
            ! $account
            || ! $account->canCharge()
            || Payments::minimumCharge($currency) === null
            || strtoupper((string) $account->default_currency) !== strtoupper($currency)
        ) {
            throw PaymentException::unavailable();
        }

        return $account;
    }

    /** For the public business payload: may a customer pay this business now. */
    public function accepts(BusinessListing $business): bool
    {
        if (! Payments::enabled()) {
            return false;
        }

        $account = BusinessStripeAccount::query()->where('business_listing_id', $business->id)->first();

        return $account !== null
            && $account->canCharge()
            && Payments::minimumCharge((string) $account->default_currency) !== null;
    }
}
