<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Something the payment code could not square with Stripe, for a person to look at (3-14). */
class PaymentReconciliationIssue extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'details' => 'array',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];
}
