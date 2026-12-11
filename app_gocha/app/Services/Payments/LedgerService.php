<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\PaymentLedgerEntry;
use App\Support\LedgerEntryType;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * The internal ledger (3-14, design section 10): one row per Stripe balance
 * transaction on a business's account, unique on the transaction id, so every
 * write is safe to repeat. Amounts and fees are copied from Stripe; nothing is
 * computed. A row is never changed, except that a fee Stripe had not reported
 * yet (NULL) is filled in once it is known.
 */
class LedgerService
{
    /**
     * @param  array<string, mixed>  $bt  a balance transaction (StripeGateway shape)
     * @return array{entry: PaymentLedgerEntry, created: bool, mismatch: bool}
     */
    public function record(array $bt, string $account, ?Order $order, bool $reconciled = false): array
    {
        [$gochaFee, $stripeFee] = $this->fees($bt, $order);
        $existing = PaymentLedgerEntry::query()->where('stripe_balance_transaction_id', $bt['id'])->first();

        if (! $existing) {
            try {
                $entry = PaymentLedgerEntry::query()->create([
                    'order_id' => $order?->id,
                    'business_listing_id' => $order?->business_listing_id,
                    'stripe_account_id' => $account,
                    'entry_type' => LedgerEntryType::fromBalanceTransaction((string) $bt['type'], (int) $bt['amount'], $bt['source'] ?? null),
                    'currency' => strtoupper((string) $bt['currency']),
                    'gross_minor' => (int) $bt['amount'],
                    'gocha_fee_minor' => $gochaFee,
                    'stripe_fee_minor' => $stripeFee,
                    'net_minor' => (int) $bt['net'],
                    'stripe_balance_transaction_id' => (string) $bt['id'],
                    'stripe_object_id' => $bt['source'] ?? null,
                    'occurred_at' => CarbonImmutable::createFromTimestampUTC((int) $bt['created']),
                    'reconciled_at' => $reconciled ? now() : null,
                ]);

                return ['entry' => $entry, 'created' => true, 'mismatch' => false];
            } catch (UniqueConstraintViolationException) {
                $existing = PaymentLedgerEntry::query()->where('stripe_balance_transaction_id', $bt['id'])->firstOrFail();
            }
        }

        $mismatch = (int) $existing->gross_minor !== (int) $bt['amount']
            || (int) $existing->net_minor !== (int) $bt['net']
            || strtoupper((string) $bt['currency']) !== $existing->currency
            || ($existing->gocha_fee_minor !== null && $gochaFee !== null && $existing->gocha_fee_minor !== $gochaFee)
            || ($existing->stripe_fee_minor !== null && $stripeFee !== null && $existing->stripe_fee_minor !== $stripeFee);

        if (! $mismatch) {
            if ($existing->gocha_fee_minor === null && $gochaFee !== null) {
                $existing->gocha_fee_minor = $gochaFee;
            }
            if ($existing->stripe_fee_minor === null && $stripeFee !== null) {
                $existing->stripe_fee_minor = $stripeFee;
            }
            if ($existing->order_id === null && $order !== null) {
                $existing->order_id = $order->id;
                $existing->business_listing_id = $order->business_listing_id;
            }
            if ($reconciled) {
                $existing->reconciled_at = now();
            }
            $existing->save();
        }

        return ['entry' => $existing, 'created' => false, 'mismatch' => $mismatch];
    }

    /**
     * Gocha's fee and Stripe's fee from `fee_details`, or NULL while Stripe's
     * lines do not yet add up to the transaction's fee. Stripe's own lines
     * (`stripe_fee`, and `tax` on it) are summed as Stripe's fee.
     *
     * @param  array<string, mixed>  $bt
     * @return array{0: int|null, 1: int|null}
     */
    private function fees(array $bt, ?Order $order): array
    {
        $gocha = 0;
        $other = 0;
        foreach ((array) ($bt['fee_details'] ?? []) as $line) {
            if (($line['type'] ?? null) === 'application_fee') {
                $gocha += (int) $line['amount'];
            } else {
                $other += (int) $line['amount'];
            }
        }

        if ($gocha + $other !== (int) ($bt['fee'] ?? 0)) {
            return [null, null];
        }

        // The application fee is created a moment after the charge: a sale
        // that owes Gocha a fee and shows none is not final yet.
        $isSale = in_array($bt['type'] ?? null, ['charge', 'payment'], true);
        if ($isSale && $gocha === 0 && $order !== null && (int) $order->fee_minor > 0) {
            return [null, $other];
        }

        return [$gocha, $other];
    }
}
