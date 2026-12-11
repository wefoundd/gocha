<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row of the fee history (3-14). Insert only; the newest row is current. */
class PlatformFeeSetting extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = [
        'fee_bps' => 'integer',
        'refund_returns_fee' => 'boolean',
        'effective_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'feeBps' => $this->fee_bps,
            'refundReturnsFee' => $this->refund_returns_fee,
            'changedByUserId' => $this->changed_by_user_id,
            'effectiveAt' => $this->effective_at?->toIso8601String(),
        ];
    }
}
