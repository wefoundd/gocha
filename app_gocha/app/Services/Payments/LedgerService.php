<?php

namespace App\Services\Payments;

use App\Models\BusinessListing;
use App\Models\Order;
use App\Models\PaymentLedgerEntry;
use App\Support\LedgerEntryType;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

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
                $entry = $this->withBusinessOf($order, fn (?int $listingId) => PaymentLedgerEntry::query()->create([
                    'order_id' => $order?->id,
                    'business_listing_id' => $listingId,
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
                ]));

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
            if ($reconciled) {
                $existing->reconciled_at = now();
            }
            if ($existing->order_id === null && $order !== null) {
                $this->withBusinessOf($order, function (?int $listingId) use ($existing, $order) {
                    $existing->order_id = $order->id;
                    $existing->business_listing_id = $listingId;
                    $existing->save();
                });
            } else {
                $existing->save();
            }
        }

        return ['entry' => $existing, 'created' => false, 'mismatch' => $mismatch];
    }

    /**
     * Write a row that references `$order` and its business, in a short
     * transaction holding the business row shared, with the business id as
     * it is under that lock (NULL once the business is deleted).
     *
     * The row's foreign keys take a shared lock on the business and on the
     * order in the middle of the INSERT. On this schema InnoDB checks the
     * business key first (its index comes before the order's), the lock
     * order of docs/design/orders.md section 5, so the INSERT alone could not
     * deadlock with a deletion (business exclusive, then the orders); taking
     * the business here keeps that true whatever the index order. What did
     * fail: the business id came from the caller's copy of the order, loaded
     * before a deletion committed, and then failed its foreign key (1452);
     * the webhook failed until a redelivery or the replay read the order
     * again. Read under the business lock, the id is NULL once the business
     * is gone.
     *
     * The callers write after `markOrderPaid` (or a refund or dispute) has
     * committed, outside any transaction; the duplicate check in `record`
     * stays outside this one, so its reads are never from an older snapshot.
     *
     * @template T
     *
     * @param  Closure(int|null): T  $write
     * @return T
     */
    private function withBusinessOf(?Order $order, Closure $write): mixed
    {
        if ($order === null) {
            return $write(null);
        }

        return DB::transaction(function () use ($order, $write) {
            // Unlocked: the link only ever becomes NULL.
            $listingId = Order::query()->whereKey($order->id)->value('business_listing_id');
            if ($listingId !== null) {
                BusinessListing::query()->whereKey((int) $listingId)->sharedLock()->first(['id']);
            }
            // Again, locked, so it is the latest: NULL if the business was
            // deleted while this waited.
            $listingId = Order::query()->whereKey($order->id)->sharedLock()->value('business_listing_id');

            return $write($listingId !== null ? (int) $listingId : null);
        });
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
