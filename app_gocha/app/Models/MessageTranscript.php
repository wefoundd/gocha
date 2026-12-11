<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The transcript of one voice note (2-08). Read only through
 * VoiceTranscriptionService, which applies the consent rules.
 */
class MessageTranscript extends Model
{
    public const PENDING = 'pending';

    /** Claimed by a worker; shown to clients as pending. */
    public const PROCESSING = 'processing';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const UNAVAILABLE = 'unavailable';

    protected $fillable = ['message_id', 'status', 'text', 'language', 'translations', 'reason'];

    protected $hidden = ['text', 'translations'];

    protected $casts = [
        'text' => 'encrypted',
        'translations' => 'encrypted:array',
    ];

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
