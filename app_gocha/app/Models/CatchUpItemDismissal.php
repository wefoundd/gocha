<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 4-06: a Catch Up item its reader dismissed (reader, message, signal).
 */
class CatchUpItemDismissal extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'conversation_id',
        'message_id',
        'signal',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];
}
