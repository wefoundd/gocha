<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One AI budget in one period (docs/design/ai-pipeline.md). Written only by AiBudget. */
class AiBudgetCounter extends Model
{
    protected $guarded = [];

    protected $casts = [
        'spent_micros' => 'integer',
        'calls' => 'integer',
        'refusals' => 'integer',
    ];
}
