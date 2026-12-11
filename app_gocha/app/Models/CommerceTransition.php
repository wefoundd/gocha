<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Audit trail (3-10): one row per status change of an order or reservation.
 * Who (`actor`, `actor_user_id`), from, to, when, and a reason code. Written
 * only by CommerceService; never updated or deleted.
 */
class CommerceTransition extends Model
{
    public const ORDER = 'order';
    public const RESERVATION = 'reservation';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'actor' => $this->actor,
            'from' => $this->from_status,
            'to' => $this->to_status,
            'reason' => $this->reason,
            'note' => $this->note,
            'at' => $this->created_at?->toIso8601String(),
        ];
    }
}
