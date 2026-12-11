<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One Stripe balance transaction on a business's account (3-14, design
 * section 10). Written only by LedgerService. Amounts are signed minor units;
 * the fees are Stripe's own `fee_details`, never computed here.
 */
class PaymentLedgerEntry extends Model
{
    protected $table = 'payment_ledger';

    protected $guarded = ['id'];

    protected $casts = [
        'gross_minor' => 'integer',
        'gocha_fee_minor' => 'integer',
        'stripe_fee_minor' => 'integer',
        'net_minor' => 'integer',
        'occurred_at' => 'datetime',
        'reconciled_at' => 'datetime',
    ];
}
