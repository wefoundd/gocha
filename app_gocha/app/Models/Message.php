<?php

namespace App\Models;

use App\Services\Chat\ChatRealtime;
use App\Services\Chat\MessageSequencer;
use App\Services\Safety\ContentFilter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Message extends Model
{
    /** What an order or reservation card (3-11) is drawn from; eager-load it for lists. */
    public const COMMERCE_RELATIONS = [
        'commerceOrder.lines',
        'commerceOrder.business',
        'commerceReservation.order',
        'commerceReservation.business',
    ];

    protected $fillable = [
        'conversation_id',
        'sender_user_id',
        'type',
        'body',
        'metadata',
        'delivered_at',
        'read_at',
        'deleted_at',
        // 4-10: set only by the server for a message it wrote (MessageSenderKind).
        'sender_kind',
    ];

    protected $casts = [
        'metadata' => 'array',
        'delivered_at' => 'datetime',
        'read_at' => 'datetime',
        'deleted_at' => 'datetime',
        'sequence' => 'integer',
    ];

    protected static function booted(): void
    {
        // Per-conversation order (docs/design/realtime.md, section 4). Assigned here so
        // every code path that creates a message gets one.
        static::creating(function (self $model) {
            if ($model->sequence === null && $model->conversation_id) {
                // Null while the columns do not exist yet (mid-deploy); numbered later.
                $sequence = app(MessageSequencer::class)->next((int) $model->conversation_id);
                if ($sequence !== null) {
                    $model->sequence = $sequence;
                }
            }
        });

        static::created(function (self $model) {
            app(ChatRealtime::class)->messageCreated($model);
        });

        // Mask objectionable words in user-written text before it is stored.
        static::saving(function (self $model) {
            if ($model->isDirty('body') && is_string($model->body)) {
                $model->body = app(ContentFilter::class)->clean($model->body);
            }
            // Group posts keep their visible text (titles, poll options) here.
            if ($model->isDirty('metadata') && is_array($model->metadata)) {
                $model->metadata = app(ContentFilter::class)->cleanArray($model->metadata);
            }
        });
    }

    /**
     * A new message takes its sequence and is inserted in one transaction, so the
     * conversation row lock taken by MessageSequencer::next() is held until the row
     * is committed and messages become visible in sequence order.
     */
    public function save(array $options = [])
    {
        if ($this->exists) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(fn () => parent::save($options));
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    public function responses(): HasMany
    {
        return $this->hasMany(MessageResponse::class);
    }

    public function transcript(): HasOne
    {
        return $this->hasOne(MessageTranscript::class);
    }

    /** The order an `order` card shows (3-11). */
    public function commerceOrder(): HasOne
    {
        return $this->hasOne(Order::class, 'message_id');
    }

    /** The reservation a `reservation` card shows (3-11). */
    public function commerceReservation(): HasOne
    {
        return $this->hasOne(Reservation::class, 'message_id');
    }

    public function hides(): HasMany
    {
        return $this->hasMany(MessageHide::class);
    }

    /**
     * Written by the server for the business (4-10), not by the person in
     * sender_user_id. Never counts as that person's reply.
     */
    public function isAutomated(): bool
    {
        return $this->sender_kind !== null;
    }

    public function isDeletedForEveryone(): bool
    {
        return $this->deleted_at !== null;
    }
}
