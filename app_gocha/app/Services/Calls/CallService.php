<?php

namespace App\Services\Calls;

use App\Exceptions\CallException;
use App\Jobs\Calls\EndDroppedParticipant;
use App\Jobs\Calls\ExpireCallRing;
use App\Models\Call;
use App\Models\CallParticipant;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Business\BusinessChatService;
use App\Support\CallEndReason;
use App\Support\CallParticipantState;
use App\Support\CallState;
use App\Support\ConversationType;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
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
        private readonly BusinessChatService $businessChats,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('gocha.calls.enabled');
    }

    public static function maxGroupParticipants(): int
    {
        return max(2, (int) config('gocha.calls.max_group_participants', 8));
    }

    /** How long a participant whose connection dropped has to come back before they count as gone. */
    public static function reconnectGraceSeconds(): int
    {
        return max(1, (int) config('gocha.calls.reconnect_grace_seconds', 15));
    }

    public static function ringTimeoutSeconds(): int
    {
        return max(5, (int) config('gocha.calls.ring_timeout_seconds', 45));
    }

    /** New calls get end-to-end media encryption (1B-07). Fixed per call when it starts. */
    public static function e2eeForNewCalls(): bool
    {
        return (bool) config('gocha.calls.e2ee');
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
    public function start(
        Conversation $conversation,
        User $initiator,
        string $kind,
        string $device,
        bool $e2eeCapable = false,
    ): Call {
        if (! $conversation->isDirectMessage() && ! $conversation->isGroup()) {
            throw new CallException('CALL_NOT_SUPPORTED', 'Calls are not available in this chat.', 422);
        }

        // A business chat (3-02): the same gate as sending a message. The customer
        // cannot call a business that is gone, not approved (3-17 suspended
        // included) or has turned chat off (403 BUSINESS_CHAT_UNAVAILABLE). The
        // owner can always call back, as they can always reply.
        $this->businessChats->assertCustomerCanSend($conversation, $initiator);

        // Read once: the call is encrypted or not for its whole life.
        $e2ee = self::e2eeForNewCalls();

        $call = $this->transaction(function () use ($conversation, $initiator, $kind, $device, $e2ee, $e2eeCapable) {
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

            if ($conversation->isDirectMessage() && UserBlock::existsBetween($initiatorId, $calleeIds[0])) {
                throw $this->blocked();
            }

            $live = $this->activeIn($conversation);
            if ($live !== null) {
                throw $this->inProgress($live);
            }

            if (CallParticipant::query()->where('active_user_id', $initiatorId)->exists()) {
                throw $this->alreadyInCall($initiatorId);
            }

            // After the answers that send the app to another call, before anyone is rung.
            if ($e2ee && ! $e2eeCapable) {
                throw $this->updateRequired();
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

            // The caller plus everyone who is actually rung (not the hidden or busy members).
            if ($conversation->isGroup() && count($ringIds) + 1 > self::maxGroupParticipants()) {
                throw new CallException('CALL_GROUP_TOO_LARGE', 'This group is too large for a call.', 422);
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
                    'e2ee' => $e2ee,
                    // A call that is over at once (everyone busy) never has a key.
                    'e2ee_key' => $e2ee && $rings ? self::newE2eeKey() : null,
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
                throw $this->alreadyInCall($initiatorId);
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

        // Before the first token: the room gets our size cap and closes soon when nobody comes.
        if ($call->isLive()) {
            $this->media->createRoom(
                (string) $call->room_name,
                $conversation->isGroup() ? self::maxGroupParticipants() : 2,
                self::ringTimeoutSeconds() + 15,
            );
        }

        return $call;
    }

    /**
     * A fresh join token for someone who is in the call, after their
     * connection dropped (POST /calls/{id}/token). The same rules as accept:
     * still a member, no block, the call is live, and only the device that
     * answered.
     */
    public function rejoin(Call $call, User $user, string $device, bool $e2eeCapable = false): Call
    {
        $call->refresh();
        $userId = (int) $user->id;
        $conversation = $call->conversation()->first();
        $row = $this->participant($call, $userId);

        if ($conversation === null || ! $conversation->allowsParticipant($user) || $row === null) {
            throw $this->forbidden();
        }

        if (! $call->isLive()) {
            throw $this->over($call);
        }

        if ($conversation->isDirectMessage()) {
            $otherId = (int) CallParticipant::query()->where('call_id', $call->id)->where('user_id', '!=', $userId)->value('user_id');
            if (UserBlock::existsBetween($userId, $otherId)) {
                throw $this->blocked();
            }
        }

        if ($row->state !== CallParticipantState::ACCEPTED) {
            throw new CallException('CALL_NOT_JOINED', 'You are not in this call.', 409, $this->ids($call));
        }

        if ($row->accepted_device !== $device) {
            throw $this->answeredElsewhere($call);
        }

        if ($call->e2ee && ! $e2eeCapable) {
            throw $this->updateRequired($call);
        }

        return $call;
    }

    /**
     * Answer a ringing call, or join a group call that is already going on.
     * Repeating it from the same device is harmless; a second device of the
     * same user is refused with CALL_ANSWERED_ELSEWHERE.
     */
    public function accept(Call $call, User $user, string $device, bool $e2eeCapable = false): Call
    {
        return $this->transaction(function () use ($call, $user, $device, $e2eeCapable) {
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

            // Before any change: a build that cannot encrypt neither answers nor stops the ring
            // on the user's other devices.
            if ($call->e2ee && ! $e2eeCapable) {
                throw $this->updateRequired($call);
            }

            // Also before any change: an encrypted call whose key cannot be read gives no token,
            // so answering it would only stop the ring and leave nobody able to join.
            if ($call->e2ee && self::readableE2eeKey($call) === null) {
                throw $this->encryptionUnavailable($call);
            }

            if ($row !== null && $row->state === CallParticipantState::ACCEPTED) {
                if ($row->accepted_device === $device) {
                    return $call;
                }

                throw $this->answeredElsewhere($call);
            }

            if (CallParticipant::query()->where('active_user_id', $userId)->exists()) {
                throw $this->alreadyInCall($userId);
            }

            // The group cap counts who is in the call now, so late joiners (rejoins, members
            // added after the start) cannot pass it. The room has the same cap at the provider.
            if ($conversation->isGroup()
                && CallParticipant::query()
                    ->where('call_id', $call->id)
                    ->where('state', CallParticipantState::ACCEPTED)
                    ->count() >= self::maxGroupParticipants()) {
                throw new CallException('CALL_GROUP_TOO_LARGE', 'This call is full.', 422, $this->ids($call));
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
                        // A new visit: an old session or drop marker must not end it.
                        'provider_session_id' => null,
                        'provider_left_at' => null,
                    ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->alreadyInCall($userId);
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

            if ($call->started_at->copy()->addMinutes($this->maxCallMinutes())->isFuture()) {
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
     * @return array{expired: int, stale: int, dropped: int, reconciled: int}
     */
    public function sweep(): array
    {
        // First, so a drop it confirms is ended below and a return it sees cancels one.
        $reconciled = $this->reconcile();

        $droppedRows = CallParticipant::query()
            ->where('state', CallParticipantState::ACCEPTED)
            ->where('provider_left_at', '<=', now()->subSeconds(self::reconnectGraceSeconds()))
            ->get(['call_id', 'user_id']);

        $dropped = 0;
        foreach ($droppedRows as $row) {
            $dropped += $this->endDropped((int) $row->call_id, (int) $row->user_id) ? 1 : 0;
        }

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
            ->where('started_at', '<=', now()->subMinutes($this->maxCallMinutes()))
            ->pluck('id');

        $stale = 0;
        foreach ($old as $callId) {
            $stale += $this->endStale((int) $callId) ? 1 : 0;
        }

        return ['expired' => $expired, 'stale' => $stale, 'dropped' => $dropped, 'reconciled' => $reconciled];
    }

    /**
     * Catch up with webhooks the provider dropped (it drops them when this API
     * is slow). For each call answered a while ago, ask the provider who is in
     * its room:
     *
     * - no such room: the room closed, the call ends (`room_finished`);
     * - an accepted participant who is in the room: a lost join, recorded, and a
     *   pending drop is cancelled;
     * - one who is not: their drop starts now (`provider_left_at`), and the
     *   dropped-participant step ends it once the grace is over. Seen again in
     *   the room before that, it is cancelled. So it takes two polls a sweep
     *   apart to take someone out;
     * - an empty room whose every participant was already gone for longer than
     *   the grace: the call ends (`room_finished`).
     *
     * A provider that cannot answer changes nothing, and after a few failures in
     * a row the rest waits for the next run.
     *
     * @return int calls and participants changed
     */
    public function reconcile(): int
    {
        if ($this->media->name() !== LiveKitMediaProvider::NAME) {
            return 0;
        }

        $calls = Call::query()
            ->where('state', CallState::ACTIVE)
            ->where('answered_at', '<=', now()->subSeconds(self::reconcileAfterSeconds()))
            ->inRandomOrder()
            ->limit(max(1, (int) config('gocha.calls.reconcile_per_run', 100)))
            ->get(['id', 'room_name']);

        $changed = 0;
        $failures = 0;
        foreach ($calls as $call) {
            $polledAt = now();
            $presence = $this->media->roomPresence((string) $call->room_name);
            if ($presence === null) {
                if (++$failures >= 3) {
                    break;
                }

                continue;
            }
            $failures = 0;

            try {
                $changed += $this->reconcileCall((int) $call->id, $presence, $polledAt);
            } catch (Throwable $e) {
                // One call must never stop the sweep.
                report($e);
            }
        }

        return $changed;
    }

    private static function reconcileAfterSeconds(): int
    {
        return max(30, (int) config('gocha.calls.reconcile_after_seconds', 120));
    }

    private function reconcileCall(int $callId, CallRoomPresence $presence, Carbon $polledAt): int
    {
        return $this->transaction(function () use ($callId, $presence, $polledAt) {
            $call = Call::query()->whereKey($callId)->lockForUpdate()->first();
            if ($call === null || $call->state !== CallState::ACTIVE) {
                return 0;
            }

            if (! $presence->roomExists) {
                $this->close($call, CallEndReason::ROOM_FINISHED);

                return 1;
            }

            $grace = self::reconnectGraceSeconds();
            $rows = CallParticipant::query()
                ->where('call_id', $call->id)
                ->where('state', CallParticipantState::ACCEPTED)
                ->get();

            $goneLongEnough = $rows->isNotEmpty() && $presence->participants === [] && $rows->every(
                fn (CallParticipant $row) => $row->provider_left_at !== null
                    && $row->provider_left_at->lte($polledAt->copy()->subSeconds($grace)),
            );
            if ($goneLongEnough) {
                $this->close($call, CallEndReason::ROOM_FINISHED);

                return 1;
            }

            $changed = 0;
            foreach ($rows as $row) {
                // A webhook or an accept touched this row after the poll: it knows better.
                if ($row->updated_at !== null && $row->updated_at->gte($polledAt->copy()->startOfSecond())) {
                    continue;
                }

                $sid = $presence->participants[(string) $row->user_id] ?? null;
                if ($sid !== null) {
                    $update = [];
                    if ($sid !== '' && $row->provider_session_id !== $sid) {
                        $update['provider_session_id'] = $sid;
                    }
                    if ($row->provider_left_at !== null) {
                        $update['provider_left_at'] = null;
                    }
                    if ($update !== []) {
                        $row->forceFill($update)->save();
                        $changed++;
                    }

                    continue;
                }

                // Not in the room. Someone who answered moments ago may still be connecting.
                if ($row->provider_left_at !== null
                    || ($row->joined_at !== null && $row->joined_at->gt($polledAt->copy()->subSeconds(self::reconcileAfterSeconds())))) {
                    continue;
                }

                $row->forceFill(['provider_left_at' => $polledAt])->save();
                $changed++;
            }

            return $changed;
        });
    }

    /**
     * How long a call may stay live before the sweep closes it. With the null
     * provider there is no media and no webhook to say that someone left, so
     * nobody can still be in the call after a few hours: the limit is shorter.
     */
    private function maxCallMinutes(): int
    {
        $key = $this->media->name() === NullMediaProvider::NAME ? 'max_call_minutes_without_provider' : 'max_call_minutes';

        return max(1, (int) config('gocha.calls.'.$key, 720));
    }

    /**
     * The reconnect grace is over: a participant whose connection dropped and
     * who did not come back leaves the call (a 1:1 call ends). Does nothing
     * when they came back, so it is safe early, late or twice.
     */
    public function endDropped(int $callId, int $userId): bool
    {
        return $this->transaction(function () use ($callId, $userId) {
            $call = Call::query()->whereKey($callId)->lockForUpdate()->first();
            $row = $call !== null ? $this->participant($call, $userId) : null;
            if ($call === null || ! $call->isLive() || $row === null || $row->state !== CallParticipantState::ACCEPTED
                || $row->provider_left_at === null
                || $row->provider_left_at->copy()->addSeconds(self::reconnectGraceSeconds())->isFuture()) {
                return false;
            }

            $this->leaveLocked($call, $row, CallEndReason::HANGUP);

            return true;
        });
    }

    /**
     * Calls were switched off: close every live call (reason `disabled`), so
     * nobody stays "in a call" and blocked by ALREADY_IN_CALL.
     *
     * @return int how many calls were closed
     */
    public function closeAllLive(): int
    {
        $closed = 0;
        foreach (Call::query()->live()->pluck('id') as $callId) {
            $closed += $this->closeDisabled((int) $callId) ? 1 : 0;
        }

        return $closed;
    }

    /** Close one live call because calls are switched off. Harmless on a call that is over. */
    public function closeDisabled(int $callId): bool
    {
        return $this->transaction(function () use ($callId) {
            $call = Call::query()->whereKey($callId)->lockForUpdate()->first();
            if ($call === null || ! $call->isLive()) {
                return false;
            }

            $this->close($call, CallEndReason::DISABLED);

            return true;
        });
    }

    /**
     * A block was made between two users: end a live 1:1 call between them.
     * Ending deletes the room, which takes both out of the media too.
     *
     * @return int how many calls were ended
     */
    public function endForBlock(int $userA, int $userB): int
    {
        $callIds = Call::query()
            ->live()
            ->whereHas('conversation', fn ($conversations) => $conversations->where('type', ConversationType::DM))
            ->whereHas('participants', fn ($rows) => $rows->where('user_id', $userA))
            ->whereHas('participants', fn ($rows) => $rows->where('user_id', $userB))
            ->pluck('id');

        $ended = 0;
        foreach ($callIds as $callId) {
            $ended += $this->transaction(function () use ($callId) {
                $call = Call::query()->whereKey($callId)->lockForUpdate()->first();
                if ($call === null || ! $call->isLive()) {
                    return 0;
                }

                $this->close($call, CallEndReason::BLOCKED);

                return 1;
            });
        }

        return $ended;
    }

    /**
     * An admin disabled this user (3-17): they leave every call they are in,
     * as if they hung up. A 1:1 call ends and its room is deleted; in a group
     * call that goes on they are removed from the room. That takes them out
     * of the media at once, whatever join token they still hold. A call that
     * only rings for them is left to its ring timeout: their devices have no
     * session or push token left, and a join token needs a session.
     *
     * @return int how many calls they left
     */
    public function endForDisabledUser(int $userId): int
    {
        $callIds = Call::query()
            ->live()
            ->whereHas('participants', fn ($rows) => $rows->where('user_id', $userId)->where('state', CallParticipantState::ACCEPTED))
            ->pluck('id');

        $left = 0;
        foreach ($callIds as $callId) {
            $left += $this->transaction(function () use ($callId, $userId) {
                $call = Call::query()->whereKey($callId)->lockForUpdate()->first();
                $row = $call?->isLive() ? $this->participant($call, $userId) : null;
                if ($row === null || $row->state !== CallParticipantState::ACCEPTED) {
                    return 0;
                }

                $this->leaveLocked($call, $row, CallEndReason::HANGUP);

                return 1;
            });
        }

        return $left;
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
        $kick = false;

        $changed = $this->transaction(function () use ($callId, $userId, $event, &$kick) {
            $kick = false;
            $call = Call::query()->whereKey($callId)->lockForUpdate()->first();
            $row = $call !== null && $userId !== null ? $this->participant($call, $userId) : null;
            $inCall = $call !== null && $call->isLive() && $row !== null && $row->state === CallParticipantState::ACCEPTED;

            if ($event->type === CallWebhookEvent::PARTICIPANT_JOINED) {
                // In the room but not in the call (declined, left, call over, never
                // rung): a token outlived their place, so they are taken out.
                if (! $inCall) {
                    $kick = $event->identity !== null;

                    return false;
                }

                // This visit's session is now the current one; only its own leave counts,
                // and coming back within the grace cancels a pending drop.
                if ($event->participantSid === null || $row->provider_session_id === $event->participantSid) {
                    return false;
                }
                // A late join from an earlier visit must not replace this visit's session.
                if ($event->occurredAt !== null && $row->joined_at !== null && $event->occurredAt->lt($row->joined_at->copy()->subSeconds(2))) {
                    return false;
                }
                $row->forceFill(['provider_session_id' => $event->participantSid, 'provider_left_at' => null])->save();

                return true;
            }

            if ($call === null || ! $call->isLive()) {
                return false;
            }

            if ($event->type === CallWebhookEvent::ROOM_FINISHED) {
                $this->close($call, CallEndReason::ROOM_FINISHED);

                return true;
            }

            if (! $inCall) {
                return false;
            }

            // participant_left. While the call still rings only the caller is in the room,
            // and a dropped connection there must not cancel the call: the ring timeout
            // or room_finished ends it.
            if ($call->state === CallState::RINGING || $row->provider_left_at !== null) {
                return false;
            }

            if (! $this->isCurrentVisit($call, $row, $event)) {
                return false;
            }

            // A reconnect is a leave and a join 0.1 s apart, so the leave only
            // counts if no new join comes within the grace (endDropped).
            $row->forceFill(['provider_left_at' => now()])->save();
            $this->scheduleDropCheck((int) $call->id, (int) $row->user_id);

            return true;
        });

        if ($kick) {
            $this->media->removeParticipant((string) $event->room, (string) $event->identity);
        }

        return $changed;
    }

    /**
     * Whether a participant_left belongs to the user's current visit to the
     * room. Once a join was seen, only a leave with that join's session id
     * counts. Before that, a leave from before the answer (the caller's ringing
     * phase) or from before the user's latest join is a late one and is ignored.
     */
    private function isCurrentVisit(Call $call, CallParticipant $row, CallWebhookEvent $event): bool
    {
        if ($row->provider_session_id !== null) {
            return $event->participantSid !== null && hash_equals($row->provider_session_id, $event->participantSid);
        }

        if ($event->occurredAt === null) {
            return true;
        }

        foreach ([$call->answered_at, $row->joined_at] as $since) {
            if ($since !== null && $event->occurredAt->lt($since)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A join token for someone who is in the call. Refused for everyone else,
     * whatever they are to the conversation.
     */
    public function joinToken(Call $call, User $user): CallJoinToken
    {
        $row = $this->participant($call, (int) $user->id);
        // Read again: rejoin holds no lock, so the call may have ended (and lost its key) since.
        $fresh = Call::query()->whereKey($call->getKey())->first();

        if ($fresh === null || ! $fresh->isLive() || $row === null || $row->state !== CallParticipantState::ACCEPTED) {
            throw new CallException('CALL_NOT_JOINED', 'You are not in this call.', 409, $this->ids($call));
        }

        // Fail closed: an encrypted call without its key gets no token at all.
        $key = $fresh->e2ee ? self::readableE2eeKey($fresh) : null;
        if ($fresh->e2ee && $key === null) {
            throw $this->encryptionUnavailable($call);
        }

        $join = $this->media->mintJoinToken(
            (string) $fresh->room_name,
            (string) $user->id,
            $user->chatDisplayName(),
            max(30, (int) config('gocha.calls.join_token_ttl_seconds', 60)),
        );

        return $key !== null ? $join->withE2eeKey($key) : $join;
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
            ->update([
                'state' => CallParticipantState::LEFT,
                'active_user_id' => null,
                'left_at' => now(),
                'provider_session_id' => null,
                'provider_left_at' => null,
            ]);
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
            // The call goes on: take the leaver out of the media too. Never blocks the leave.
            $room = (string) $call->room_name;
            DB::afterCommit(fn () => $this->media->removeParticipant($room, (string) $userId));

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
                // The media key lives only as long as the call.
                'e2ee_key' => null,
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

        // Disconnects everyone still in the media. A failure never blocks the end.
        if ($reason !== CallEndReason::ROOM_FINISHED) {
            $room = (string) $call->room_name;
            DB::afterCommit(fn () => $this->media->deleteRoom($room));
        }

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

    private function scheduleDropCheck(int $callId, int $userId): void
    {
        $delay = self::reconnectGraceSeconds();

        DB::afterCommit(function () use ($callId, $userId, $delay) {
            try {
                // On a sync queue this runs at once and does nothing (not due yet);
                // the sweep command then ends it.
                EndDroppedParticipant::dispatch($callId, $userId)->delay(now()->addSeconds($delay));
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

    /** The call's media key, or null when it is gone or cannot be read (the app key changed). */
    private static function readableE2eeKey(Call $call): ?string
    {
        try {
            $key = $call->e2ee_key;
        } catch (DecryptException) {
            return null;
        }

        return is_string($key) && $key !== '' ? $key : null;
    }

    private function encryptionUnavailable(Call $call): CallException
    {
        return new CallException('CALL_ENCRYPTION_UNAVAILABLE', 'This call can\'t be joined right now.', 409, $this->ids($call));
    }

    /** 32 random bytes, base64. The apps use this text as the shared key as it is. */
    private static function newE2eeKey(): string
    {
        return base64_encode(random_bytes(32));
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

    /** Carries the user's current call, so the app can offer to go back to it or hang it up. */
    private function alreadyInCall(int $userId): CallException
    {
        $current = Call::query()
            ->whereIn('id', CallParticipant::query()->where('active_user_id', $userId)->select('call_id'))
            ->first();

        return new CallException(
            'ALREADY_IN_CALL',
            'You are already in a call.',
            409,
            $current !== null
                ? ['callId' => (int) $current->id, 'conversationId' => (int) $current->conversation_id, 'state' => $current->state]
                : [],
        );
    }

    /** The app did not say it can encrypt call media (no X-Gocha-Call-E2EE header): an old build. */
    private function updateRequired(?Call $call = null): CallException
    {
        return new CallException(
            'CALL_UPDATE_REQUIRED',
            'Update Gocha to use calls.',
            426,
            $call !== null ? $this->ids($call) : [],
        );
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
