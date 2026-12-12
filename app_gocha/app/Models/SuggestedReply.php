<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 4-07: the cached reply options of one reader for one chat
 * (App\Services\SuggestedReplies\SuggestedReplyService).
 */
class SuggestedReply extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'conversation_id',
        'message_id',
        'source_hash',
        'language',
        'options',
        'generated_at',
        'dismissed_at',
    ];

    protected $casts = [
        'options' => 'array',
        'generated_at' => 'datetime',
        'dismissed_at' => 'datetime',
    ];
}
