<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CatchUpBrief extends Model
{
    protected $fillable = [
        'user_id',
        'conversation_id',
        'summary',
        'attention',
        'plans',
        'items',
        'priority',
        'source_message_id',
        'source_message_ids',
        'source_hash',
        'source_created_at',
        'generated_at',
    ];

    protected $casts = [
        'attention' => 'array',
        'plans' => 'array',
        // 4-05: [{kind: needs_attention|follow_up, reason, messageId}]; null before 4-05.
        'items' => 'array',
        // 4-05 review: the ids of the messages in the prompt; null on older briefs.
        'source_message_ids' => 'array',
        'source_created_at' => 'datetime',
        'generated_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }
}
