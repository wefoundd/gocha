<?php

namespace App\Services\Chat;

use App\Exceptions\GroupPostException;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\MessageResponse;
use App\Models\User;
use App\Models\UserBlock;
use App\Support\MessagePreview;
use App\Support\MessageType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GroupPostService
{
    public const RSVP_CHOICES = ['going', 'maybe', 'cant'];

    public const LOCATION_KINDS = ['pickup', 'meetup', 'ship'];

    /** Seats a ride can offer (2-06). The poster is not counted. */
    public const RIDE_MAX_SEATS = 8;

    /** The `message_responses.choice` of a rider who said "I'm in". */
    public const RIDE_CHOICE = 'rider';

    public function __construct(private readonly ChatMediaStorage $media) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(Conversation $conversation, User $sender, array $input, ?UploadedFile $image = null): Message
    {
        $type = (string) ($input['type'] ?? '');
        if (! MessageType::isInteractive($type)) {
            throw ValidationException::withMessages([
                'type' => ['That post type is not supported.'],
            ]);
        }

        if (! $conversation->isGroup()) {
            throw new GroupPostException(
                'GROUP_ONLY',
                'Offers, polls, RSVPs and rides can be posted in groups.',
                422,
            );
        }

        $metadata = match ($type) {
            MessageType::OFFER => $this->offerMetadata($input, $sender, $image),
            MessageType::POLL => $this->pollMetadata($input),
            MessageType::RSVP => $this->rsvpMetadata($input),
            MessageType::RIDE => $this->rideMetadata($input),
            default => throw ValidationException::withMessages([
                'type' => ['That post type is not supported.'],
            ]),
        };

        $body = match ($type) {
            MessageType::OFFER => (string) $metadata['offer']['title'],
            MessageType::POLL => (string) $metadata['poll']['question'],
            MessageType::RSVP => (string) $metadata['rsvp']['title'],
            MessageType::RIDE => $metadata['ride']['origin'].' → '.$metadata['ride']['destination'],
            default => '',
        };

        return DB::transaction(function () use ($conversation, $sender, $type, $body, $metadata) {
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'sender_user_id' => $sender->id,
                'type' => $type,
                'body' => $body,
                'metadata' => $metadata,
            ]);

            $conversation->forceFill([
                'last_message_body' => MessagePreview::post($type, $body),
                'last_message_at' => $message->created_at,
                'last_message_sender_user_id' => $sender->id,
            ])->save();

            ConversationParticipant::query()
                ->where('conversation_id', $conversation->id)
                ->where('user_id', '!=', $sender->id)
                // Blocked people (either direction) do not get unread bumps.
                ->whereNotIn('user_id', UserBlock::hiddenUserIdsFor((int) $sender->id))
                ->increment('unread_count');

            ConversationParticipant::query()
                ->where('conversation_id', $conversation->id)
                ->where('user_id', $sender->id)
                ->update([
                    'last_read_at' => $message->created_at,
                    'unread_count' => 0,
                ]);

            return $message->fresh(['responses.user', 'sender']);
        });
    }

    /**
     * `selected` (optional, 2-05) makes a vote explicit: true = make sure this
     * choice is voted, false = make sure it is not. Without it a vote toggles,
     * as shipped apps expect.
     *
     * @param  array{action: string, choice?: string|null, selected?: bool|null}  $input
     */
    public function act(Conversation $conversation, Message $message, User $actor, array $input): Message
    {
        if ((int) $message->conversation_id !== (int) $conversation->id) {
            throw new GroupPostException('NOT_FOUND', 'Message not found in this conversation.', 404);
        }

        if (! MessageType::isInteractive((string) $message->type)) {
            throw new GroupPostException('NOT_INTERACTIVE', 'This message cannot be claimed or voted on.', 422);
        }

        if ($message->isDeletedForEveryone()) {
            throw $this->deletedPost();
        }

        $action = (string) $input['action'];

        $updated = DB::transaction(function () use ($message, $actor, $action, $input) {
            // Lock order (docs/design/orders.md section 5): users before the message. A
            // response row's insert takes a shared lock on the actor's user (foreign key);
            // taken after the message lock, it deadlocked with a writer holding users and
            // waiting for the message (4-07 SuggestedReplyService::store).
            User::query()->whereKey($actor->id)->sharedLock()->first(['id']);
            $locked = Message::query()->whereKey($message->id)->lockForUpdate()->firstOrFail();
            // Checked again under the lock: it may have been deleted a moment ago.
            if ($locked->isDeletedForEveryone()) {
                throw $this->deletedPost();
            }
            $locked->load(['responses.user', 'sender']);

            match ($action) {
                'claim' => $this->claim($locked, $actor),
                'unclaim' => $this->unclaim($locked, $actor),
                'taken' => $this->markTaken($locked, $actor),
                'release' => $this->release($locked, $actor),
                'vote' => $this->vote(
                    $locked,
                    $actor,
                    (string) ($input['choice'] ?? ''),
                    isset($input['selected']) ? (bool) $input['selected'] : null,
                ),
                'close' => $this->close($locked, $actor),
                'join' => $this->joinRide($locked, $actor),
                'leave' => $this->leaveRide($locked, $actor),
                default => throw ValidationException::withMessages([
                    'action' => ['That action is not supported.'],
                ]),
            };

            return $locked->fresh(['responses.user', 'sender']);
        });

        // Every member sees the new state of the post (docs/design/realtime.md).
        // Resolved here, not injected: the payload factory depends on this service.
        app(ChatRealtime::class)->messageUpdated($updated);

        return $updated;
    }

    private function deletedPost(): GroupPostException
    {
        return new GroupPostException('NOT_FOUND', 'This post was deleted.', 404);
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(Message $message, User $viewer): array
    {
        $message->loadMissing(['responses.user', 'sender']);

        return match ($message->type) {
            MessageType::OFFER => ['offer' => $this->offerPayload($message, $viewer)],
            MessageType::POLL => ['poll' => $this->pollPayload($message, $viewer)],
            MessageType::RSVP => ['rsvp' => $this->rsvpPayload($message, $viewer)],
            MessageType::RIDE => ['ride' => $this->ridePayload($message, $viewer)],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function offerMetadata(array $input, User $sender, ?UploadedFile $image): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            throw ValidationException::withMessages([
                'title' => ['Title is required.'],
            ]);
        }

        $locationKind = (string) ($input['locationKind'] ?? 'pickup');
        if (! in_array($locationKind, self::LOCATION_KINDS, true)) {
            $locationKind = 'pickup';
        }

        $imagePath = null;
        if ($image) {
            $imagePath = $this->media->storeOfferImage($image, (int) $sender->id);
        }

        return [
            'offer' => [
                'title' => Str::limit($title, 120, ''),
                'description' => Str::limit(trim((string) ($input['description'] ?? '')), 500, ''),
                'location' => Str::limit(trim((string) ($input['location'] ?? '')), 120, ''),
                'locationKind' => $locationKind,
                'imagePath' => $imagePath,
                'quantity' => 1,
                'status' => 'available',
                'closedByPoster' => false,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function pollMetadata(array $input): array
    {
        $question = trim((string) ($input['question'] ?? ''));
        if ($question === '') {
            throw ValidationException::withMessages([
                'question' => ['Question is required.'],
            ]);
        }

        $kind = (string) ($input['kind'] ?? 'vote');
        if (! in_array($kind, ['vote', 'multi'], true)) {
            $kind = 'vote';
        }

        $rawOptions = $input['options'] ?? [];
        if (! is_array($rawOptions)) {
            $rawOptions = [];
        }

        $options = [];
        foreach ($rawOptions as $option) {
            $text = trim(is_string($option) ? $option : (string) ($option['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $options[] = [
                'id' => 'o'.(count($options) + 1),
                'text' => Str::limit($text, 80, ''),
            ];
        }

        if (count($options) < 2) {
            throw ValidationException::withMessages([
                'options' => ['Add at least two options.'],
            ]);
        }

        if (count($options) > 12) {
            $options = array_slice($options, 0, 12);
        }

        return [
            'poll' => [
                'kind' => $kind,
                'question' => Str::limit($question, 200, ''),
                'anonymous' => (bool) ($input['anonymous'] ?? false),
                'closed' => false,
                'options' => $options,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function rsvpMetadata(array $input): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            throw ValidationException::withMessages([
                'title' => ['Title is required.'],
            ]);
        }

        return [
            'rsvp' => [
                'title' => Str::limit($title, 120, ''),
                'when' => Str::limit(trim((string) ($input['when'] ?? '')), 80, ''),
                'where' => Str::limit(trim((string) ($input['where'] ?? '')), 120, ''),
                'closed' => false,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function rideMetadata(array $input): array
    {
        $errors = [];
        $origin = trim((string) ($input['origin'] ?? ''));
        $destination = trim((string) ($input['destination'] ?? ''));
        $date = trim((string) ($input['date'] ?? ''));
        $time = trim((string) ($input['time'] ?? ''));
        $seats = $input['seats'] ?? null;

        if ($origin === '') {
            $errors['origin'] = ['Where does the ride leave from?'];
        }
        if ($destination === '') {
            $errors['destination'] = ['Where is the ride going?'];
        }
        // Formats and ranges are checked by the controller; these are the required ones.
        if ($date === '') {
            $errors['date'] = ['Pick a date.'];
        }
        if ($time === '') {
            $errors['time'] = ['Pick a time.'];
        }
        if (! is_numeric($seats) || (int) $seats < 1 || (int) $seats > self::RIDE_MAX_SEATS) {
            $errors['seats'] = ['Seats must be between 1 and '.self::RIDE_MAX_SEATS.'.'];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'ride' => [
                'origin' => Str::limit($origin, 120, ''),
                'destination' => Str::limit($destination, 120, ''),
                'date' => $date,
                'time' => $time,
                'seats' => (int) $seats,
                'closed' => false,
            ],
        ];
    }

    /**
     * "I'm in". Runs under the post's row lock (see act), so the seat count
     * read here cannot change before the new rider row is written: two people
     * tapping for the last seat get one seat and one RIDE_FULL.
     */
    private function joinRide(Message $message, User $actor): void
    {
        $this->assertType($message, MessageType::RIDE);
        $ride = $this->rideState($message);

        if ((int) $message->sender_user_id === (int) $actor->id) {
            throw new GroupPostException('OWN_RIDE', 'You posted this ride.', 422);
        }

        $riders = $message->responses->where('choice', self::RIDE_CHOICE);
        // A second "I'm in" (another device, a double tap) changes nothing.
        if ($riders->contains(fn (MessageResponse $row) => (int) $row->user_id === (int) $actor->id)) {
            return;
        }

        if ($ride['closed']) {
            throw new GroupPostException('CLOSED', 'This ride is closed.');
        }
        if ($riders->count() >= $ride['seats']) {
            throw new GroupPostException('RIDE_FULL', 'This ride is full.');
        }

        MessageResponse::query()->create([
            'message_id' => $message->id,
            'user_id' => $actor->id,
            'choice' => self::RIDE_CHOICE,
        ]);
    }

    private function leaveRide(Message $message, User $actor): void
    {
        $this->assertType($message, MessageType::RIDE);

        if ($this->rideState($message)['closed']) {
            throw new GroupPostException('CLOSED', 'This ride is closed.');
        }

        $deleted = MessageResponse::query()
            ->where('message_id', $message->id)
            ->where('user_id', $actor->id)
            ->where('choice', self::RIDE_CHOICE)
            ->delete();

        // A stale "Leave" (left a moment ago on another device) is refused.
        if ($deleted === 0) {
            throw new GroupPostException('NOT_JOINED', 'You are not on this ride.');
        }
    }

    private function claim(Message $message, User $actor): void
    {
        $this->assertType($message, MessageType::OFFER);
        $offer = $this->offerState($message);
        if ($this->offerStatus($message) === 'taken' || ! empty($offer['closedByPoster'])) {
            $existing = $message->responses->first(
                fn (MessageResponse $row) => (int) $row->user_id === (int) $actor->id && $row->choice === 'claim',
            );
            if ($existing) {
                return;
            }
            throw new GroupPostException('ALREADY_TAKEN', 'This item is already taken.');
        }

        MessageResponse::query()->firstOrCreate([
            'message_id' => $message->id,
            'user_id' => $actor->id,
            'choice' => 'claim',
        ]);

        $this->syncOfferStatus($message);
    }

    private function unclaim(Message $message, User $actor): void
    {
        $this->assertType($message, MessageType::OFFER);
        $isPoster = (int) $message->sender_user_id === (int) $actor->id;

        $query = MessageResponse::query()
            ->where('message_id', $message->id)
            ->where('choice', 'claim');

        if (! $isPoster) {
            $query->where('user_id', $actor->id);
        }

        $deleted = $query->delete();
        if ($deleted === 0 && ! $isPoster) {
            throw new GroupPostException('NOT_CLAIMER', 'You have not claimed this item.', 422);
        }

        $meta = is_array($message->metadata) ? $message->metadata : [];
        $offer = is_array($meta['offer'] ?? null) ? $meta['offer'] : [];
        $offer['closedByPoster'] = false;
        $offer['status'] = 'available';
        $meta['offer'] = $offer;
        $message->forceFill(['metadata' => $meta])->save();
        $message->unsetRelation('responses');
        $this->syncOfferStatus($message);
    }

    private function markTaken(Message $message, User $actor): void
    {
        $this->assertType($message, MessageType::OFFER);
        if ((int) $message->sender_user_id !== (int) $actor->id) {
            throw new GroupPostException('FORBIDDEN', 'Only the poster can mark this taken.', 403);
        }
        // A stale "Mark as taken" (claimed or marked a moment ago) is refused.
        if ($this->offerStatus($message) !== 'available') {
            throw new GroupPostException('ALREADY_TAKEN', 'This item is already taken.');
        }

        $meta = is_array($message->metadata) ? $message->metadata : [];
        $offer = is_array($meta['offer'] ?? null) ? $meta['offer'] : [];
        $offer['status'] = 'taken';
        $offer['closedByPoster'] = true;
        $meta['offer'] = $offer;
        $message->forceFill(['metadata' => $meta])->save();
    }

    private function release(Message $message, User $actor): void
    {
        $this->assertType($message, MessageType::OFFER);
        if ((int) $message->sender_user_id !== (int) $actor->id) {
            throw new GroupPostException('FORBIDDEN', 'Only the poster can release this item.', 403);
        }
        // A stale "Release" (released or unclaimed a moment ago) is refused.
        if ($this->offerStatus($message) !== 'taken') {
            throw new GroupPostException('NOT_TAKEN', 'This item is not taken.');
        }

        MessageResponse::query()
            ->where('message_id', $message->id)
            ->where('choice', 'claim')
            ->delete();

        $meta = is_array($message->metadata) ? $message->metadata : [];
        $offer = is_array($meta['offer'] ?? null) ? $meta['offer'] : [];
        $offer['status'] = 'available';
        $offer['closedByPoster'] = false;
        $meta['offer'] = $offer;
        $message->forceFill(['metadata' => $meta])->save();
        $message->unsetRelation('responses');
    }

    private function vote(Message $message, User $actor, string $choice, ?bool $selected): void
    {
        $choice = trim($choice);
        if ($message->type === MessageType::RSVP) {
            $this->voteRsvp($message, $actor, $choice, $selected);

            return;
        }

        $this->assertType($message, MessageType::POLL);
        $poll = $this->pollState($message);
        if ($poll['closed']) {
            throw new GroupPostException('CLOSED', 'This poll is closed.', 422);
        }

        $optionIds = array_map(fn (array $option) => $option['id'], $poll['options']);
        if (! in_array($choice, $optionIds, true)) {
            throw ValidationException::withMessages([
                'choice' => ['That option is not on this poll.'],
            ]);
        }

        if (! $this->applyVote($message, $actor, $choice, $selected)) {
            return;
        }

        if ($poll['kind'] !== 'multi') {
            MessageResponse::query()
                ->where('message_id', $message->id)
                ->where('user_id', $actor->id)
                ->delete();
        }

        MessageResponse::query()->create([
            'message_id' => $message->id,
            'user_id' => $actor->id,
            'choice' => $choice,
        ]);
    }

    private function voteRsvp(Message $message, User $actor, string $choice, ?bool $selected): void
    {
        $rsvp = $this->rsvpState($message);
        if ($rsvp['closed']) {
            throw new GroupPostException('CLOSED', 'This RSVP is closed.', 422);
        }

        if (! in_array($choice, self::RSVP_CHOICES, true)) {
            throw ValidationException::withMessages([
                'choice' => ['Choose going, maybe, or cant.'],
            ]);
        }

        if (! $this->applyVote($message, $actor, $choice, $selected)) {
            return;
        }

        MessageResponse::query()
            ->where('message_id', $message->id)
            ->where('user_id', $actor->id)
            ->delete();

        MessageResponse::query()->create([
            'message_id' => $message->id,
            'user_id' => $actor->id,
            'choice' => $choice,
        ]);
    }

    /**
     * The part of a vote that depends on the actor's current vote for this
     * choice. Returns true when the caller should go on and add the vote.
     *
     * - `selected` null (shipped apps): toggle, so an existing vote is removed.
     * - `selected` true: an existing vote stays (a stale tap is a no-op).
     * - `selected` false: the vote is removed if there is one, never added.
     */
    private function applyVote(Message $message, User $actor, string $choice, ?bool $selected): bool
    {
        $existing = MessageResponse::query()
            ->where('message_id', $message->id)
            ->where('user_id', $actor->id)
            ->where('choice', $choice)
            ->first();

        if ($selected === false) {
            $existing?->delete();

            return false;
        }

        if ($existing) {
            if ($selected === null) {
                $existing->delete();
            }

            return false;
        }

        return true;
    }

    private function close(Message $message, User $actor): void
    {
        if ((int) $message->sender_user_id !== (int) $actor->id) {
            throw new GroupPostException('FORBIDDEN', 'Only the poster can close this.', 403);
        }

        $meta = is_array($message->metadata) ? $message->metadata : [];
        if ($message->type === MessageType::POLL) {
            $poll = is_array($meta['poll'] ?? null) ? $meta['poll'] : [];
            $poll['closed'] = true;
            $meta['poll'] = $poll;
        } elseif ($message->type === MessageType::RSVP) {
            $rsvp = is_array($meta['rsvp'] ?? null) ? $meta['rsvp'] : [];
            $rsvp['closed'] = true;
            $meta['rsvp'] = $rsvp;
        } elseif ($message->type === MessageType::RIDE) {
            $ride = is_array($meta['ride'] ?? null) ? $meta['ride'] : [];
            // A stale "Close ride" (closed a moment ago on another device) is refused.
            if (! empty($ride['closed'])) {
                throw new GroupPostException('CLOSED', 'This ride is already closed.');
            }
            $ride['closed'] = true;
            $meta['ride'] = $ride;
        } else {
            throw new GroupPostException('NOT_INTERACTIVE', 'This post cannot be closed.', 422);
        }

        $message->forceFill(['metadata' => $meta])->save();
    }

    private function syncOfferStatus(Message $message): void
    {
        $message->load('responses');
        $claims = $message->responses->where('choice', 'claim')->count();
        $meta = is_array($message->metadata) ? $message->metadata : [];
        $offer = is_array($meta['offer'] ?? null) ? $meta['offer'] : [];
        $quantity = max(1, (int) ($offer['quantity'] ?? 1));
        $closed = (bool) ($offer['closedByPoster'] ?? false);
        $offer['status'] = ($closed || $claims >= $quantity) ? 'taken' : 'available';
        $meta['offer'] = $offer;
        $message->forceFill(['metadata' => $meta])->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function offerPayload(Message $message, User $viewer): array
    {
        $offer = $this->offerState($message);
        $claims = $message->responses->where('choice', 'claim')->values();
        $claimer = $claims->first();
        $myClaimed = $claims->contains(fn (MessageResponse $row) => (int) $row->user_id === (int) $viewer->id);
        $imagePath = is_string($offer['imagePath'] ?? null) ? $offer['imagePath'] : null;
        $status = $this->offerStatus($message);

        return [
            'title' => (string) ($offer['title'] ?? $message->body),
            'description' => (string) ($offer['description'] ?? ''),
            'location' => (string) ($offer['location'] ?? ''),
            'locationKind' => (string) ($offer['locationKind'] ?? 'pickup'),
            'imageUrl' => $this->media->url($imagePath),
            'status' => $status,
            'quantity' => max(1, (int) ($offer['quantity'] ?? 1)),
            'claimedCount' => $claims->count(),
            'claimedByUserId' => $claimer?->user_id,
            'claimedByName' => $claimer?->user?->chatDisplayName(),
            'myClaimed' => $myClaimed,
            'canClaim' => $status === 'available' && ! $myClaimed,
            'canMarkTaken' => (int) $message->sender_user_id === (int) $viewer->id
                && $status === 'available',
            'canRelease' => (int) $message->sender_user_id === (int) $viewer->id
                && $status === 'taken',
            'canUnclaim' => $myClaimed && $status === 'taken',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pollPayload(Message $message, User $viewer): array
    {
        $poll = $this->pollState($message);
        $responses = $message->responses;
        $mine = $responses
            ->where('user_id', $viewer->id)
            ->pluck('choice')
            ->values()
            ->all();
        $anonymous = (bool) $poll['anonymous'];

        $options = [];
        foreach ($poll['options'] as $option) {
            $voters = $responses->where('choice', $option['id']);
            $options[] = [
                'id' => $option['id'],
                'text' => $option['text'],
                'count' => $voters->count(),
                'selected' => in_array($option['id'], $mine, true),
                'voters' => $anonymous
                    ? []
                    : $voters->map(fn (MessageResponse $row) => [
                        'userId' => (int) $row->user_id,
                        'name' => $row->user?->chatDisplayName() ?? 'Gocha user',
                    ])->values()->all(),
            ];
        }

        return [
            'kind' => $poll['kind'],
            'question' => $poll['question'],
            'anonymous' => $anonymous,
            'closed' => (bool) $poll['closed'],
            'options' => $options,
            'totalVotes' => $responses->count(),
            'myChoices' => $mine,
            'canClose' => (int) $message->sender_user_id === (int) $viewer->id && ! $poll['closed'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rsvpPayload(Message $message, User $viewer): array
    {
        $rsvp = $this->rsvpState($message);
        $responses = $message->responses;
        $mine = $responses->first(fn (MessageResponse $row) => (int) $row->user_id === (int) $viewer->id);

        $counts = [];
        $voters = [];
        foreach (self::RSVP_CHOICES as $choice) {
            $rows = $responses->where('choice', $choice);
            $counts[$choice] = $rows->count();
            $voters[$choice] = $rows->map(fn (MessageResponse $row) => [
                'userId' => (int) $row->user_id,
                'name' => $row->user?->chatDisplayName() ?? 'Gocha user',
            ])->values()->all();
        }

        return [
            'title' => $rsvp['title'],
            'when' => $rsvp['when'],
            'where' => $rsvp['where'],
            'closed' => (bool) $rsvp['closed'],
            'counts' => $counts,
            'voters' => $voters,
            'myChoice' => $mine?->choice,
            'canClose' => (int) $message->sender_user_id === (int) $viewer->id && ! $rsvp['closed'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ridePayload(Message $message, User $viewer): array
    {
        $ride = $this->rideState($message);
        $riders = $message->responses->where('choice', self::RIDE_CHOICE)->values();
        $isPoster = (int) $message->sender_user_id === (int) $viewer->id;
        $joined = $riders->contains(fn (MessageResponse $row) => (int) $row->user_id === (int) $viewer->id);
        $taken = $riders->count();
        $left = max(0, $ride['seats'] - $taken);
        $closed = $ride['closed'];

        return [
            'origin' => $ride['origin'],
            'destination' => $ride['destination'],
            'date' => $ride['date'],
            'time' => $ride['time'],
            'seats' => $ride['seats'],
            'seatsTaken' => $taken,
            'seatsLeft' => $left,
            'full' => $left === 0,
            'closed' => $closed,
            'riders' => $riders->map(fn (MessageResponse $row) => [
                'userId' => (int) $row->user_id,
                'name' => $row->user?->chatDisplayName() ?? 'Gocha user',
            ])->all(),
            'myJoined' => $joined,
            'canJoin' => ! $isPoster && ! $joined && ! $closed && $left > 0,
            'canLeave' => $joined && ! $closed,
            'canClose' => $isPoster && ! $closed,
        ];
    }

    /**
     * @return array{origin: string, destination: string, date: string, time: string, seats: int, closed: bool}
     */
    private function rideState(Message $message): array
    {
        $meta = is_array($message->metadata) ? $message->metadata : [];
        $ride = is_array($meta['ride'] ?? null) ? $meta['ride'] : [];

        return [
            'origin' => (string) ($ride['origin'] ?? ''),
            'destination' => (string) ($ride['destination'] ?? ''),
            'date' => (string) ($ride['date'] ?? ''),
            'time' => (string) ($ride['time'] ?? ''),
            'seats' => max(1, (int) ($ride['seats'] ?? 1)),
            'closed' => (bool) ($ride['closed'] ?? false),
        ];
    }

    /**
     * `available` or `taken`. Offers saved without a `status` (early builds)
     * count as taken once they have as many claims as their quantity, or the
     * poster closed them.
     */
    private function offerStatus(Message $message): string
    {
        $offer = $this->offerState($message);
        $status = $offer['status'] ?? null;
        if ($status === 'available' || $status === 'taken') {
            return $status;
        }

        $claims = $message->relationLoaded('responses')
            ? $message->responses->where('choice', 'claim')->count()
            : $message->responses()->where('choice', 'claim')->count();
        $quantity = max(1, (int) ($offer['quantity'] ?? 1));

        return (! empty($offer['closedByPoster']) || $claims >= $quantity) ? 'taken' : 'available';
    }

    /**
     * @return array<string, mixed>
     */
    private function offerState(Message $message): array
    {
        $meta = is_array($message->metadata) ? $message->metadata : [];

        return is_array($meta['offer'] ?? null) ? $meta['offer'] : [];
    }

    /**
     * @return array{kind: string, question: string, anonymous: bool, closed: bool, options: list<array{id: string, text: string}>}
     */
    private function pollState(Message $message): array
    {
        $meta = is_array($message->metadata) ? $message->metadata : [];
        $poll = is_array($meta['poll'] ?? null) ? $meta['poll'] : [];
        $options = [];
        foreach ($poll['options'] ?? [] as $option) {
            if (! is_array($option) || ! isset($option['id'], $option['text'])) {
                continue;
            }
            $options[] = ['id' => (string) $option['id'], 'text' => (string) $option['text']];
        }

        return [
            'kind' => (string) ($poll['kind'] ?? 'vote'),
            'question' => (string) ($poll['question'] ?? $message->body),
            'anonymous' => (bool) ($poll['anonymous'] ?? false),
            'closed' => (bool) ($poll['closed'] ?? false),
            'options' => $options,
        ];
    }

    /**
     * @return array{title: string, when: string, where: string, closed: bool}
     */
    private function rsvpState(Message $message): array
    {
        $meta = is_array($message->metadata) ? $message->metadata : [];
        $rsvp = is_array($meta['rsvp'] ?? null) ? $meta['rsvp'] : [];

        return [
            'title' => (string) ($rsvp['title'] ?? $message->body),
            'when' => (string) ($rsvp['when'] ?? ''),
            'where' => (string) ($rsvp['where'] ?? ''),
            'closed' => (bool) ($rsvp['closed'] ?? false),
        ];
    }

    private function assertType(Message $message, string $type): void
    {
        if ($message->type !== $type) {
            throw new GroupPostException('WRONG_TYPE', 'This action does not apply to that post.', 422);
        }
    }
}
