<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The overall Catch Up summary of one reader (4-05): written by
 * CatchUpOverviewGenerator from the reader's per-chat briefs, never from raw
 * messages. Deleted with the briefs it may repeat (CatchUpBriefPurger).
 */
class CatchUpOverview extends Model
{
    protected $fillable = [
        'user_id',
        'summary',
        'source_fingerprint',
        'conversation_count',
        'generated_at',
    ];

    protected $casts = [
        'conversation_count' => 'integer',
        'generated_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
