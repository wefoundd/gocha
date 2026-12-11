<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One refund of an order's payment (3-14, design section 4). Written only by
 * RefundService, under the order lock. `seq` is the `n` of the Stripe
 * idempotency key `gocha:order:{id}:refund:{n}`.
 */
class OrderRefund extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'seq' => 'integer',
        'amount_minor' => 'integer',
        'refund_application_fee' => 'boolean',
        'succeeded_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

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
            'source' => $this->source,
            'failureReason' => $this->failure_reason,
            'createdAt' => $this->created_at?->toIso8601String(),
            'succeededAt' => $this->succeeded_at?->toIso8601String(),
        ];
    }
}
