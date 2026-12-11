<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One paid AI call (docs/design/ai-pipeline.md). Ids, tokens and cost only: never text. */
class AiUsageLedger extends Model
{
    public const RESERVED = 'reserved';

    public const SETTLED = 'settled';

    public const FAILED = 'failed';

    public const RELEASED = 'released';

    protected $table = 'ai_usage_ledger';

    protected $guarded = [];

    protected $casts = [
        'estimate_micros' => 'integer',
        'cost_micros' => 'integer',
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'latency_ms' => 'integer',
        'settled_at' => 'datetime',
    ];
}
