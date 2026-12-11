<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A verified Stripe webhook event, stored by id before it is handled (3-14, design section 3.4). */
class StripeEvent extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'livemode' => 'boolean',
        'attempts' => 'integer',
        'claimed_at' => 'datetime',
        'processed_at' => 'datetime',
        'stripe_created_at' => 'datetime',
    ];
}
