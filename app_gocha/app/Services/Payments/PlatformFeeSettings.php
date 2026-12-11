<?php

namespace App\Services\Payments;

use App\Models\PlatformFeeSetting;
use App\Models\User;
use InvalidArgumentException;

/**
 * Gocha's fee setting and its history (3-14, design sections 2.3 and 4). The
 * newest row is current; before any row, the config defaults. A change is a
 * new row and applies to orders created after it: every order carries its own
 * copy (`fee_bps`, `fee_minor`, `fee_refundable`).
 */
class PlatformFeeSettings
{
    /**
     * @return array{feeBps: int, refundReturnsFee: bool}
     */
    public function current(): array
    {
        $row = PlatformFeeSetting::query()->orderByDesc('id')->first();

        return [
            'feeBps' => $row ? (int) $row->fee_bps : (int) config('payments.default_fee_bps'),
            'refundReturnsFee' => $row ? (bool) $row->refund_returns_fee : (bool) config('payments.default_refund_returns_fee'),
        ];
    }

    /** NULL keeps the current value of that setting. */
    public function change(?int $feeBps, ?bool $refundReturnsFee, ?User $admin): PlatformFeeSetting
    {
        $current = $this->current();
        $feeBps ??= $current['feeBps'];
        $refundReturnsFee ??= $current['refundReturnsFee'];

        if ($feeBps < 0 || $feeBps > (int) config('payments.max_fee_bps')) {
            throw new InvalidArgumentException('Fee out of range.');
        }

        return PlatformFeeSetting::query()->create([
            'fee_bps' => $feeBps,
            'refund_returns_fee' => $refundReturnsFee,
            'changed_by_user_id' => $admin?->id,
            'effective_at' => now(),
            'created_at' => now(),
        ]);
    }
}
