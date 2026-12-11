<?php

namespace App\Services\Calls;

use App\Exceptions\CallException;
use App\Jobs\Calls\ExpireCallRing;
use App\Models\Call;
use App\Models\CallParticipant;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\User;
use App\Models\UserBlock;
use App\Support\CallEndReason;
use App\Support\CallParticipantState;
use App\Support\CallState;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The call state machine (docs/design/calls-backend.md, section 3). Every
 * state change of a call or a call participant happens here and nowhere else.
 *
 * How races are settled: each action runs in one transaction that first takes
 * the row lock of the call, and each state change is a conditional update
 * (`WHERE state = <the state it expects>`) whose affected-row count is
 * checked. Two actions on one call therefore run one after the other, and the
 * second one sees what the first one did: it either does nothing (the same
 * action repeated) or is refused with a code that says who won.
 *
 * Lock order: the conversation row (start only), then the call row, then
 * participant rows, then the conversation row again for the call-log message.
 * A deadlock retries (three attempts).
 */
class CallService
{
    public function __construct(
        private readonly CallRealtime $realtime,
        private readonly CallLog $log,
        private readonly CallMediaProvider $media,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('gocha.calls.enabled');
    }

    public static function ringTimeoutSeconds(): int
    {
        return max(5, (int) config('gocha.calls.ring_timeout_seconds', 45));
    }

    /**
     * The device a request comes from, for "answered elsewhere". The app's own
     * device id when it sends one, otherwise the sign-in it uses.
     */
    public static function deviceKey(?string $deviceId, ?int $accessTokenId): string
    {
        if ($deviceId !== null && $deviceId !== '') {
            return 'device:'.$deviceId;
        }

        return $accessTokenId !== null ? 'token:'.$accessTokenId : 'session';
    }

    public function activeIn(Conversation $conversation): ?Call
    {
        return Call::query()
            ->where('active_conversation_id', $conversation->id)
            ->first();
    }

    /**
     * Start a call and ring the other members. The caller is in the call from
     * the start. When nobody can be rung because they are all in another call,
     * the call is recorded as missed (busy) and returned in that state.
     */
    public function start(Conversation $conversation, User $initiator, string $kind, string $device): Call
    {
        if (! $conversation->isDirectMessage() && ! $conversation->isGroup()) {
            throw new CallException('CALL_NOT_SUPPORTED', 'Calls are not available in this chat.', 422);
        }

        return $this->transaction(function () use ($conversation, $initiator, $kind, $device) {
            // One start at a time per conversation; the unique index is the backstop.
            Conversation::query()->whereKey($conversation->id)->lockForUpdate()->first();

            $initiatorId = (int) $initiator->id;
            $memberIds = ConversationParticipant::query()
                ->where('conversation_id', $conversation->id)
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if (! in_array($initiatorId, $memberIds, true)) {
                throw $this->forbidden();
            }

            $calleeIds = array_values(array_diff($memberIds, [$initiatorId]));
            if ($calleeIds === []) {
                throw new CallException('CALL_NO_PARTICIPANTS', 'There is nobody to call in this chat.', 422);
            }

            if ($conversation->isDirectMessage()) {
                if (UserBlock::existsBetween($initiatorId, $calleeIds[0])) {
                    throw $this->blocked();
                }
            } elseif (count($memberIds) > (int) config('gocha.calls.max_group_participants', 32)) {
                throw new CallException('CALL_GROUP_TOO_LARGE', 'This group is too large for a call.', 422);
            }

            $live = $this->activeIn($conversation);
            if ($live !== null) {
                throw $this->inProgress($live);
            }

            if (CallParticipant::query()->where('active_user_id', $initiatorId)->exists()) {
                throw $this->alreadyInCall();
            }

            // Group only: a block between a member and the caller means that member is not rung.
            $hiddenIds = $conversation->isGroup()
                ? array_values(array_intersect($calleeIds, UserBlock::hiddenUserIdsFor($initiatorId)))
                : [];
            $busyIds = CallParticipant::query()
                ->whereIn('active_user_id', array_diff($calleeIds, $hiddenIds))
                ->pluck('active_user_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $ringIds = array_values(array_diff($calleeIds, $hiddenIds, $busyIds));

            if ($ringIds === [] && $busyIds === []) {
                throw new CallException('CALL_NO_PARTICIPANTS', 'There is nobody to call in this chat.', 422);
            }

            $now = now();
            $rings = $ringIds !== [];

            try {
                $call = Call::query()->create([
                    'conversation_id' => $conversation->id,
                    'initiator_user_id' => $initiatorId,
                    'kind' => $kind,
                    'state' => $rings ? CallState::RINGING : CallState::MISSED,
                    'end_reason' => $rings ? null : CallEndReason::BUSY,
                    'room_name' => self::newRoomName(),
                    'active_conversation_id' => $rings ? $conversation->id : null,
                    'started_at' => $now,
                    'ended_at' => $rings ? null : $now,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->inProgress($this->activeIn($conversation));
            }

            try {
                CallParticipant::query()->create([
                    'call_id' => $call->id,
                    'user_id' => $initiatorId,
                    'state' => $rings ? CallParticipantState::ACCEPTED : CallParticipantState::LEFT,
                    'active_user_id' => $rings ? $initiatorId : null,
                    'accepted_device' => $device,
                    'joined_at' => $now,
                    'left_at' => $rings ? null : $now,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->alreadyInCall();
            }

            foreach ($calleeIds as $calleeId) {
                [$state, $reason] = match (true) {
                    in_array($calleeId, $hiddenIds, true) => [CallParticipantState::INVITED, null],
                    in_array($calleeId, $busyIds, true) => [CallParticipantState::MISSED, CallEndReason::BUSY],
                    default => [CallParticipantState::RINGING, null],
                };

                CallParticipant::query()->create([
                    'call_id' => $call->id,
                    'user_id' => $calleeId,
                    'state' => $state,
                    'reason' => $reason,
                ]);
            }

            if (! $rings) {
                $this->log->write($call);
                $this->realtime->missed($call);

                return $call;
            }

            $this->realtime->ringing($call, $ringIds);
            if ($busyIds !== []) {
                $this->realtime->missed($call, $busyIds, CallEndReason::BUSY);
            }
            $this->scheduleRingTimeout($call);

            return $call;
        });
    }

    /**
     * Answer a ringing call, or join a group call that is already going on.
     * Repeating it from the same device is harmless; a second device of the
     * same user is refused with CALL_ANSWERED_ELSEWHERE.
     */
    public function accept(Call $call, User $user, string $device): Call
    {
        return $this->transaction(function () use ($call, $user, $device) {
            $call = $this->lock($call);
            $userId = (int) $user->id;
            $conversation = $call->conversation()->first();

            if ($conversation === null || ! $conversation->allowsParticipant($user)) {
                throw $this->forbidden();
            }

            $row = $this->participant($call, $userId);
            if ($row === null && ! $conversation->isGroup()) {
                throw $this->forbidden();
            }

            if (! $call->isLive()) {
                throw $this->over($call);
            }

            if ($conversation->isDirectMessage()
                && UserBlock::existsBetween($userId, (int) $call->initiator_user_id)
                && $userId !== (int) $call->initiator_user_id) {
                throw $this->blocked();
            }

            if ($row !== null && $row->state === CallParticipantState::ACCEPTED) {
                if ($row->accepted_device === $device) {
                    return $call;
                }

                throw $this->answeredElsewhere($call);
            }

            if (CallParticipant::query()->where('active_user_id', $userId)->exists()) {
                throw $this->alreadyInCall();
            }

            // A member who was added to the group after the call started.
            $row ??= CallParticipant::query()->create([
                'call_id' => $call->id,
                'user_id' => $userId,
                'state' => CallParticipantState::INVITED,
            ]);

            try {
                $changed = CallParticipant::query()
                    ->whereKey($row->id)
                    ->where('state', '!=', CallParticipantState::ACCEPTED)
                    ->update([
                        'state' => CallParticipantState::ACCEPTED,
                        'reason' => null,
                        'active_user_id' => $userId,
                        'accepted_device' => $device,
                        'joined_at' => now(),
                        'left_at' => null,
                    ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->alreadyInCall();
            }

            if ($changed !== 1) {
                throw $this->answeredElsewhere($call);
            }

            $firstAnswer = false;
            if ($call->state === CallState::RINGING) {
                $answered = Call::query()
                    ->whereKey($call->id)
                    ->where('state', CallState::RINGING)
                    ->update(['state' => CallState::ACTIVE, 'answered_at' => now()]);

                if ($answered !== 1) {
                    // Cancelled or timed out first. Rolls the participant change back.
                    throw $this->over($call->refresh());
                }

                $firstAnswer = true;
            }

            $call->refresh();
            $this->realtime->accepted(
                $call,
                $userId,
                str_starts_with($device, 'device:') ? substr($device, 7) : null,
                $firstAnswer,
            );

            return $call;
        });
    }

    /**
     * A callee says no. In a 1:1 chat that ends the call; in a group the call
     * ends only when nobody is left who could still answer.
     */
    public function decline(Call $call, User $user): Call
    {
        return $this->transaction(function () use ($call, $user) {
            $call = $this->lock($call);
            $userId = (int) $user->id;
            $row = $this->participant($call, $userId) ?? throw $this->forbidden();

            if ($userId === (int) $call->initiator_user_id) {
                throw new CallException('CALL_INVALID_ACTION', 'The caller cancels or leaves the call.', 409);
            }

            if ($row->state === CallParticipantState::DECLINED) {
                return $call;
            }

            if (! $call->isLive()) {
                throw $this->over($call);
            }

            if ($row->state === CallParticipantState::ACCEPTED) {
                throw new CallException('CALL_ALREADY_ACCEPTED', 'This call was already answered.', 409, $this->ids($call));
            }

            $changed = CallParticipant::query()
                ->whereKey($row->id)
                ->where('state', CallParticipantState::RINGING)
                ->update(['state' => CallParticipantState::DECLINED, 'left_at' => now()]);

            if ($changed !== 1) {
                throw new CallException('CALL_NOT_RINGING', 'This call is not ringing for you.', 409, $this->ids($call));
            }

            $callOver = false;
            if ($call->state === CallState::RINGING && ! $this->anyoneRinging($call)) {
                // Everyone said no: declined. Some were busy: missed.
                $allDeclined = ! CallParticipant::query()
                    ->where('call_id', $call->id)
                    ->where('state', CallParticipantState::MISSED)
                    ->exists();

                $call = $allDeclined
                    ? $this->finish($call, CallState::RINGING, CallState::DECLINED, CallEndReason::DECLINED)
                    : $this->finish($call, CallState::RINGING, CallState::MISSED, CallEndReason::BUSY);
                $callOver = true;
            }

            $this->realtime->declined($call, $userId, $callOver);

            return $call;
        });
    }

    /** The caller hangs up before anyone answered. */
    public function cancel(Call $call, User $user): Call
    {
        return $this->transaction(function () use ($call, $user) {
            $call = $this->lock($call);

            if ((int) $user->id !== (int) $call->initiator_user_id) {
                throw $this->forbidden();
            }

            if ($call->state === CallState::CANCELLED) {
                return $call;
            }

            if ($call->state === CallState::ACTIVE) {
                throw new CallException('CALL_ALREADY_ACCEPTED', 'This call was already answered.', 409, $this->ids($call));
            }

            if (! $call->isLive()) {
                throw $this->over($call);
            }

            $call = $this->finish($call, CallState::RINGING, CallState::CANCELLED, CallEndReason::CANCELLED);
            $this->realtime->cancelled($call, (int) $user->id);

            return $call;
        });
    }

    /**
     * Someone in the call hangs up. A 1:1 call ends; a group call ends when
     * the last one leaves. Harmless on a call that is already over.
     */
    public function leave(Call $call, User $user): Call
    {
        return $this->transaction(function () use ($call, $user) {
            $call = $this->lock($call);
            $row = $this->participant($call, (int) $user->id) ?? throw $this->forbidden();

            if (! $call->isLive() || $row->state === CallParticipantState::LEFT) {
                return $call;
            }

            if ($row->state !== CallParticipantState::ACCEPTED) {
                throw new CallException('CALL_NOT_JOINED', 'You are not in this call.', 409, $this->ids($call));
            }

            return $this->leaveLocked($call, $row, CallEndReason::HANGUP);
        });
    }

    /**
     * Ring timeout. Does nothing before the timeout has passed, so it is safe
     * to run early, twice, or from both the delayed job and the sweep.
     *
     * @return bool true when something changed
     */
    public function expireRing(int $callId): bool
    {
        return $this->transaction(function () use ($callId) {
            $call = Call::query()->whereKey($callId)->lockForUpdate()->first();
            if ($call === null || ! $call->isLive() || $call->started_at === null) {
                return false;
            }

            if ($call->started_at->copy()->addSeconds(self::ringTimeoutSeconds())->isFuture()) {
                return false;
            }

            if ($call->state === CallState::RINGING) {
                $call = $this->finish($call, CallState::RINGING, CallState::MISSED, CallEndReason::TIMEOUT);
                $this->realtime->missed($call);

                return true;
            }

            // A group call that was answered: the others stop ringing, the call goes on.
            $ringingIds = CallParticipant::query()
                ->where('call_id', $call->id)
                ->where('state', CallParticipantState::RINGING)
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            if ($ringingIds === []) {
                return false;
            }

            CallParticipant::query()
                ->where('call_id', $call->id)
                ->where('state', CallParticipantState::RINGING)
                ->update(['state' => CallParticipantState::MISSED, 'reason' => CallEndReason::TIMEOUT]);

            $this->realtime->missed($call, $ringingIds, CallEndReason::TIMEOUT);
            foreach ($ringingIds as $userId) {
                $this->realtime->participant($call, $userId, CallParticipantState::MISSED, CallEndReason::TIMEOUT);
            }

            return true;
        });
    }

    /**
     * Close a call that has been live for longer than any real call, for
     * example after a lost webhook. Without this the conversation and its
     * participants would stay "in a call" forever.
     */
    public function endStale(int $callId): bool
    {
        return $this->transaction(function () use ($callId) {
            $call = Call::query()->whereKey($callId)->lockForUpdate()->first();
            if ($call === null || ! $call->isLive() || $call->started_at === null) {
                return false;
            }

            $maxMinutes = max(1, (int) config('gocha.calls.max_call_minutes', 720));
            if ($call->started_at->copy()->addMinutes($maxMinutes)->isFuture()) {
                return false;
            }

            $this->close($call, CallEndReason::STALE);

            return true;
        });
    }

    /**
     * Run the ring timeouts that are due and close stale calls. The safety net
     * behind the delayed job (`gocha:calls-sweep`, every minute).
     *
     * @return array{expired: int, stale: int}
     */
    public function sweep(): array
    {
        $rungOut = Call::query()
            ->live()
            ->where('started_at', '<=', now()->subSeconds(self::ringTimeoutSeconds()))
            ->where(function ($query) {
                $query->where('state', CallState::RINGING)
                    ->orWhereHas('participants', fn ($rows) => $rows->where('state', CallParticipantState::RINGING));
            })
            ->pluck('id');

        $expired = 0;
        foreach ($rungOut as $callId) {
            $expired += $this->expireRing((int) $callId) ? 1 : 0;
        }

        $old = Call::query()
            ->live()
            ->where('started_at', '<=', now()->subMinutes(max(1, (int) config('gocha.calls.max_call_minutes', 720))))
            ->pluck('id');

        $stale = 0;
        foreach ($old as $callId) {
            $stale += $this->endStale((int) $callId) ? 1 : 0;
        }

        return ['expired' => $expired, 'stale' => $stale];
    }

    /**
     * Act on a verified provider webhook. Every branch checks the current
     * state first, so a repeated or late webhook changes nothing.
     *
     * @return bool true when something changed
     */
    public function handleWebhook(CallWebhookEvent $event): bool
    {
        if ($event->room === null || $event->type === CallWebhookEvent::OTHER) {
            return false;
        }

        $callId = Call::query()->where('room_name', $event->room)->value('id');
        if ($callId === null) {
            return false;
        }

        $userId = $event->identity !== null && ctype_digit($event->identity) ? (int) $event->identity : null;

        return $this->transaction(function () use ($callId, $userId, $event) {
            $call = Call::query()->whereKey($callId)->lockForUpdate()->first();
            if ($call === null || ! $call->isLive()) {
                return false;
            }

            if ($event->type === CallWebhookEvent::ROOM_FINISHED) {
                $this->close($call, CallEndReason::ROOM_FINISHED);

                return true;
            }

            $row = $userId !== null ? $this->participant($call, $userId) : null;
            if ($row === null || $row->state !== CallParticipantState::ACCEPTED) {
                return false;
            }

            if ($event->type === CallWebhookEvent::PARTICIPANT_JOINED) {
                if ($row->joined_at !== null) {
                    return false;
                }
                $row->forceFill(['joined_at' => now()])->save();

                return true;
            }

            // participant_left. While the call still rings only the caller is in the room,
            // and a dropped connection there must not cancel the call: the ring timeout
            // or room_finished ends it.
            if ($call->state === CallState::RINGING) {
                return false;
            }

            // One that is older than the user's latest join belongs to an earlier visit
            // to the room (left, then joined again) and must not end this one.
            if ($event->occurredAt !== null && $row->joined_at !== null && $event->occurredAt->lt($row->joined_at)) {
                return false;
            }

            $this->leaveLocked($call, $row, CallEndReason::HANGUP);

            return true;
        });
    }

    /**
     * A join token for someone who is in the call. Refused for everyone else,
     * whatever they are to the conversation.
     */
    public function joinToken(Call $call, User $user): CallJoinToken
    {
        $row = $this->participant($call, (int) $user->id);

        if (! $call->isLive() || $row === null || $row->state !== CallParticipantState::ACCEPTED) {
            throw new CallException('CALL_NOT_JOINED', 'You are not in this call.', 409, $this->ids($call));
        }

        return $this->media->mintJoinToken(
            (string) $call->room_name,
            (string) $user->id,
            $user->chatDisplayName(),
            max(30, (int) config('gocha.calls.join_token_ttl_seconds', 600)),
        );
    }

    private function leaveLocked(Call $call, CallParticipant $row, string $reason): Call
    {
        $userId = (int) $row->user_id;

        // The caller hanging up while it still rings is a cancel.
        if ($call->state === CallState::RINGING) {
            $call = $this->finish($call, CallState::RINGING, CallState::CANCELLED, CallEndReason::CANCELLED);
            $this->realtime->cancelled($call, $userId);

            return $call;
        }

        $changed = CallParticipant::query()
            ->whereKey($row->id)
            ->where('state', CallParticipantState::ACCEPTED)
            ->update(['state' => CallParticipantState::LEFT, 'active_user_id' => null, 'left_at' => now()]);
        if ($changed !== 1) {
            return $call;
        }

        $isGroup = (bool) $call->conversation()->first()?->isGroup();
        $othersInCall = CallParticipant::query()
            ->where('call_id', $call->id)
            ->where('state', CallParticipantState::ACCEPTED)
            ->exists();

        if ($isGroup && $othersInCall) {
            $this->realtime->participant($call, $userId, CallParticipantState::LEFT);

            return $call;
        }

        $call = $this->finish($call, CallState::ACTIVE, CallState::ENDED, $reason);
        $this->realtime->ended($call, $userId);

        return $call;
    }

    /** End a live call from the outside (room closed, stale). */
    private function close(Call $call, string $reason): Call
    {
        if ($call->state === CallState::RINGING) {
            $call = $this->finish($call, CallState::RINGING, CallState::CANCELLED, $reason);
            $this->realtime->cancelled($call, null);

            return $call;
        }

        $call = $this->finish($call, CallState::ACTIVE, CallState::ENDED, $reason);
        $this->realtime->ended($call, null);

        return $call;
    }

    /**
     * Move a live call to a final state. The update only matches while the
     * call is still in $from; if something else ended it first, this throws
     * and the surrounding transaction rolls back.
     */
    private function finish(Call $call, string $from, string $to, string $reason): Call
    {
        $now = now();

        $changed = Call::query()
            ->whereKey($call->id)
            ->where('state', $from)
            ->update([
                'state' => $to,
                'end_reason' => $reason,
                'ended_at' => $now,
                'active_conversation_id' => null,
            ]);

        if ($changed !== 1) {
            throw $this->over($call->refresh());
        }

        CallParticipant::query()
            ->where('call_id', $call->id)
            ->where('state', CallParticipantState::RINGING)
            ->update([
                'state' => CallParticipantState::MISSED,
                'reason' => match ($reason) {
                    CallEndReason::TIMEOUT, CallEndReason::CANCELLED => $reason,
                    default => CallEndReason::ENDED,
                },
            ]);

        CallParticipant::query()
            ->where('call_id', $call->id)
            ->where('state', CallParticipantState::ACCEPTED)
            ->update(['state' => CallParticipantState::LEFT, 'left_at' => $now]);

        // Nobody stays "in a call" once it is over.
        CallParticipant::query()
            ->where('call_id', $call->id)
            ->whereNotNull('active_user_id')
            ->update(['active_user_id' => null]);

        $call->refresh();
        $this->log->write($call);

        return $call;
    }

    private function scheduleRingTimeout(Call $call): void
    {
        $callId = (int) $call->id;
        $delay = self::ringTimeoutSeconds();

        DB::afterCommit(function () use ($callId, $delay) {
            try {
                // On a sync queue this runs at once and does nothing (not due yet);
                // the sweep command then ends the ring.
                ExpireCallRing::dispatch($callId)->delay(now()->addSeconds($delay));
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    private function lock(Call $call): Call
    {
        return Call::query()->whereKey($call->id)->lockForUpdate()->firstOrFail();
    }

    private function participant(Call $call, int $userId): ?CallParticipant
    {
        return CallParticipant::query()
            ->where('call_id', $call->id)
            ->where('user_id', $userId)
            ->first();
    }

    private function anyoneRinging(Call $call): bool
    {
        return CallParticipant::query()
            ->where('call_id', $call->id)
            ->where('state', CallParticipantState::RINGING)
            ->exists();
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function transaction(Closure $work): mixed
    {
        return DB::transaction($work, 3);
    }

    private static function newRoomName(): string
    {
        // 160 random bits: knowing a call id or a conversation id says nothing about the room.
        return 'gc_'.Str::lower(Str::random(32));
    }

    /** @return array<string, mixed> */
    private function ids(Call $call): array
    {
        return ['callId' => (int) $call->id, 'state' => $call->state, 'endReason' => $call->end_reason];
    }

    private function over(Call $call): CallException
    {
        return new CallException('CALL_ENDED', 'This call is over.', 409, $this->ids($call));
    }

    private function answeredElsewhere(Call $call): CallException
    {
        return new CallException('CALL_ANSWERED_ELSEWHERE', 'This call was answered on another device.', 409, $this->ids($call));
    }

    private function inProgress(?Call $call): CallException
    {
        return new CallException(
            'CALL_IN_PROGRESS',
            'There is already a call in this chat.',
            409,
            $call !== null ? $this->ids($call) : [],
        );
    }

    private function alreadyInCall(): CallException
    {
        return new CallException('ALREADY_IN_CALL', 'You are already in a call.', 409);
    }

    private function blocked(): CallException
    {
        return new CallException('USER_BLOCKED', 'You can\'t call this person.', 403);
    }

    private function forbidden(): CallException
    {
        return new CallException('FORBIDDEN', 'You are not a participant in this call.', 403);
    }
}
