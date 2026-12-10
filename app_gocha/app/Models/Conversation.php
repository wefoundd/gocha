<?php

namespace App\Models;

use App\Services\Safety\ContentFilter;
use App\Support\ConversationType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Conversation extends Model
{
    protected $fillable = [
        'type',
        'name',
        'created_by_user_id',
        'last_message_body',
        'last_message_at',
        'last_message_sender_user_id',
    ];

    protected $casts = [
        'last_message_at' => 'datetime',
        'message_sequence' => 'integer',
    ];


    protected static function booted(): void
    {
        // Mask objectionable words in user-written text before it is stored.
        static::saving(function (self $model) {
            if ($model->isDirty('last_message_body') && is_string($model->last_message_body)) {
                $model->last_message_body = app(ContentFilter::class)->clean($model->last_message_body);
            }
            if ($model->isDirty('name') && is_string($model->name)) {
                $model->name = app(ContentFilter::class)->clean($model->name);
            }
        });
    }

    public function participants(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'conversation_participants')
            ->withPivot(['last_read_at', 'unread_count'])
            ->withTimestamps();
    }

    public function participantRows(): HasMany
    {
        return $this->hasMany(ConversationParticipant::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function isDirectMessage(): bool
    {
        return $this->type === ConversationType::DM;
    }

    public function isGroup(): bool
    {
        return $this->type === ConversationType::GROUP;
    }

    public function isBroadcast(): bool
    {
        return $this->type === ConversationType::BROADCAST;
    }

    public function isBroadcastOwner(User $user): bool
    {
        return $this->isBroadcast() && (int) $this->created_by_user_id === (int) $user->id;
    }

    /**
     * The one access rule for reading a conversation, shared by the API
     * (authorizeParticipant) and the realtime channels: the user has a
     * participant row, and a broadcast list is only open to its owner.
     */
    public function allowsParticipant(User $user): bool
    {
        if ($this->isBroadcast() && ! $this->isBroadcastOwner($user)) {
            return false;
        }

        return $this->participantRows()->where('user_id', $user->id)->exists();
    }

    /**
     * Take the next message sequence for a conversation.
     *
     * Must run inside the transaction that inserts the message (Message::save()
     * guarantees that). The UPDATE takes the conversation row lock until commit,
     * which serialises concurrent senders on MySQL/MariaDB.
     */
    public static function nextMessageSequence(int $conversationId): int
    {
        $table = (new static)->getTable();
        $connection = (new static)->getConnection();

        $connection->table($table)
            ->where('id', $conversationId)
            ->update(['message_sequence' => DB::raw('message_sequence + 1')]);

        return (int) $connection->table($table)
            ->where('id', $conversationId)
            ->value('message_sequence');
    }

    public function scopeListedFor(Builder $query, User $user): Builder
    {
        return $query
            ->whereHas('participantRows', fn ($inner) => $inner->where('user_id', $user->id))
            ->where(function ($inner) use ($user) {
                $inner->where('type', '!=', ConversationType::BROADCAST)
                    ->orWhere('created_by_user_id', $user->id);
            });
    }

    public function displayNameFor(User $viewer): string
    {
        if ($this->isGroup() || $this->isBroadcast()) {
            $name = trim((string) $this->name);
            if ($name !== '') {
                return $name;
            }

            return $this->isBroadcast() ? 'Broadcast' : 'Group';
        }

        return $this->otherParticipant($viewer)?->chatDisplayName() ?? 'Conversation';
    }

    public function otherParticipant(User $viewer): ?User
    {
        return $this->participants
            ->first(fn (User $user) => $user->id !== $viewer->id);
    }
}
