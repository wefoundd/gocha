<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A card dispute on an order's charge, as Stripe reports it (3-14, design section 5). */
class OrderDispute extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'amount_minor' => 'integer',
        'evidence_due_by' => 'datetime',
        'funds_withdrawn_at' => 'datetime',
        'funds_reinstated_at' => 'datetime',
        'closed_at' => 'datetime',
    ];
}
