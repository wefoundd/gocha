<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A payout from Stripe to a business's bank, read-only (3-14, design section 6). */
class StripePayout extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'amount_minor' => 'integer',
        'arrival_date' => 'datetime',
        'stripe_created_at' => 'datetime',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'amountMinor' => $this->amount_minor,
            'currency' => $this->currency,
            'status' => $this->status,
            'arrivalDate' => $this->arrival_date?->toIso8601String(),
            'failureCode' => $this->failure_code,
            'createdAt' => $this->stripe_created_at?->toIso8601String(),
        ];
    }
}
