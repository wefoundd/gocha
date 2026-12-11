<?php

namespace App\Support;

/** `payment_ledger.entry_type` (3-14, design section 10). */
final class LedgerEntryType
{
    public const CHARGE = 'charge';
    public const REFUND = 'refund';
    public const FEE_REFUND = 'fee_refund';
    public const DISPUTE = 'dispute';
    public const DISPUTE_REVERSAL = 'dispute_reversal';
    public const ADJUSTMENT = 'adjustment';

    /** From a Stripe balance transaction type and the kind of object behind it. */
    public static function fromBalanceTransaction(string $type, int $amount, ?string $sourceId): string
    {
        $source = (string) $sourceId;

        if (in_array($type, ['charge', 'payment'], true)) {
            return self::CHARGE;
        }
        if (in_array($type, ['refund', 'payment_refund'], true)) {
            return self::REFUND;
        }
        if (str_starts_with($source, 'fr_') || $type === 'application_fee_refund') {
            return self::FEE_REFUND;
        }
        if (str_starts_with($source, 'dp_') || str_starts_with($source, 'du_')) {
            return $amount > 0 ? self::DISPUTE_REVERSAL : self::DISPUTE;
        }

        return self::ADJUSTMENT;
    }
}
