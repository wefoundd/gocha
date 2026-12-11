<?php

namespace App\Models;

use App\Services\Safety\ContentFilter;
use App\Support\ConversationType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Conversation extends Model
{
    protected $fillable = [
        'type',
        'is_business',
        'business_listing_id',
        'name',
        'created_by_user_id',
        'last_message_body',
        'last_message_at',
        'last_message_sender_user_id',
    ];

    protected $casts = [
        'last_message_at' => 'datetime',
        'message_sequence' => 'integer',
        'is_business' => 'boolean',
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

    public function businessListing(): BelongsTo
    {
        return $this->belongsTo(BusinessListing::class);
    }

    /** A customer's chat with a business (3-02): a `dm` kept apart from personal chats. */
    public function isBusinessConversation(): bool
    {
        return (bool) $this->is_business;
    }

    /** The customer in a business conversation (the one who started it). */
    public function isBusinessCustomer(User $user): bool
    {
        return $this->isBusinessConversation() && (int) $this->created_by_user_id === (int) $user->id;
    }

    /** Personal chats only: private chat lookups and contact lists never pick a business thread. */
    public function scopePersonal(Builder $query): Builder
    {
        return $query->where('conversations.is_business', false);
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

        if ($this->isBusinessConversation()) {
            // The customer sees the business; the owner sees the customer by name.
            if ($this->isBusinessCustomer($viewer)) {
                $listingName = trim((string) ($this->businessListing?->name ?? $this->name));

                return $listingName !== ''
                    ? $listingName
                    : ($this->otherParticipant($viewer)?->chatDisplayName() ?? 'Business');
            }

            return $this->otherParticipant($viewer)?->publicDisplayName() ?? 'Customer';
        }

        return $this->otherParticipant($viewer)?->chatDisplayName() ?? 'Conversation';
    }

    public function otherParticipant(User $viewer): ?User
    {
        return $this->participants
            ->first(fn (User $user) => $user->id !== $viewer->id);
    }
}
