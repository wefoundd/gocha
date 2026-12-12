<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class ConversationParticipant extends Model
{
    protected $fillable = [
        'conversation_id',
        'user_id',
        'last_read_at',
        'unread_count',
        'is_muted',
        'muted_until',
        'is_hidden',
        'is_locked',
    ];

    protected $casts = [
        'last_read_at' => 'datetime',
        'unread_count' => 'integer',
        'is_muted' => 'boolean',
        'muted_until' => 'datetime',
        'is_hidden' => 'boolean',
        'is_locked' => 'boolean',
    ];

    protected static function booted(): void
    {
        // 4-07: a person who leaves a chat or is removed from it keeps no replies
        // suggested there (made from its messages). A query-builder delete of
        // participant rows fires no event: call forgetSuggestedReplies there too.
        static::deleted(fn (self $row) => self::forgetSuggestedReplies((int) $row->conversation_id, [(int) $row->user_id]));
    }

    /**
     * Delete the suggested replies (4-07) of these people in this chat.
     *
     * @param  list<int>  $userIds
     */
    public static function forgetSuggestedReplies(int $conversationId, array $userIds): void
    {
        if ($userIds !== []) {
            SuggestedReply::query()->where('conversation_id', $conversationId)->whereIn('user_id', $userIds)->delete();
        }
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Muted right now: a timed mute ends by itself when muted_until passes.
     * Push (1A-08) must skip a participant for whom this is true.
     */
    public function isMuted(?Carbon $at = null): bool
    {
        if (! $this->is_muted) {
            return false;
        }

        return $this->muted_until === null || $this->muted_until->greaterThan($at ?? now());
    }

    /**
     * Hidden and locked chats must not show who wrote or what they wrote
     * outside the chat. Push (1A-08) sends these participants a notification
     * with no sender and no text.
     */
    public function hidesMessageContent(): bool
    {
        return (bool) $this->is_hidden || (bool) $this->is_locked;
    }

    /**
     * The viewer's own flags as the API returns them. The chat lock PIN is
     * not here: it never leaves the device.
     *
     * @return array{muted: bool, mutedUntil: string|null, hidden: bool, locked: bool}
     */
    public function chatFlags(): array
    {
        $muted = $this->isMuted();

        return [
            'muted' => $muted,
            'mutedUntil' => $muted ? $this->muted_until?->toIso8601String() : null,
            'hidden' => (bool) $this->is_hidden,
            'locked' => (bool) $this->is_locked,
        ];
    }

    /** @return array{muted: bool, mutedUntil: string|null, hidden: bool, locked: bool} */
    public static function defaultChatFlags(): array
    {
        return ['muted' => false, 'mutedUntil' => null, 'hidden' => false, 'locked' => false];
    }
}
