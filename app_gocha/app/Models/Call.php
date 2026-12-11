<?php

namespace App\Models;

use App\Support\CallState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One voice or video call in a conversation (docs/design/calls-backend.md).
 * State changes only happen in App\Services\Calls\CallService.
 */
class Call extends Model
{
    protected $fillable = [
        'conversation_id',
        'initiator_user_id',
        'kind',
        'state',
        'end_reason',
        'room_name',
        'active_conversation_id',
        'started_at',
        'answered_at',
        'ended_at',
    ];

    // The room name is a capability: it only leaves the server next to a join token.
    protected $hidden = [
        'room_name',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'answered_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiator_user_id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(CallParticipant::class);
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->whereIn('state', CallState::live());
    }

    public function isLive(): bool
    {
        return CallState::isLive((string) $this->state);
    }

    /** Seconds the call was connected; null when nobody answered. */
    public function durationSeconds(): ?int
    {
        if ($this->answered_at === null || $this->ended_at === null) {
            return null;
        }

        return max(0, (int) $this->answered_at->diffInSeconds($this->ended_at));
    }
}
