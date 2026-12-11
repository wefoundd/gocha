<?php

namespace App\Services\Calls;

use App\Events\Calls\CallAccepted;
use App\Events\Calls\CallCancelled;
use App\Events\Calls\CallDeclined;
use App\Events\Calls\CallEnded;
use App\Events\Calls\CallMissed;
use App\Events\Calls\CallParticipantChanged;
use App\Events\Calls\CallRinging;
use App\Models\Call;
use App\Models\CallParticipant;
use App\Models\ConversationParticipant;
use App\Models\User;
use App\Support\CallParticipantState;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Realtime events for calls (docs/design/calls-backend.md, section 5), in the
 * style of ChatRealtime: every event goes to private user channels, the
 * audience is worked out on the server each time, events leave after the
 * transaction commits, and a failure here never fails the request.
 *
 * Payloads hold ids and states only. A token or room name is never sent.
 */
class CallRealtime
{
    /** Tests rethrow so a bug in event building is not hidden. Production reports and carries on. */
    public bool $rethrowFailures;

    public function __construct(private readonly CallPushService $pushes)
    {
        $this->rethrowFailures = app()->runningUnitTests();
    }

    /**
     * @param  list<int>  $rungUserIds  the callees whose phones should ring
     */
    public function ringing(Call $call, array $rungUserIds): void
    {
        $payload = $this->callPayload($call);
        $initiatorId = (int) $call->initiator_user_id;

        $this->afterCommit(function () use ($call, $payload, $rungUserIds, $initiatorId) {
            // The caller's other devices hear about the outgoing call too.
            $this->send(CallRinging::class, array_merge($rungUserIds, [$initiatorId]), $payload);
            $this->pushes->ringing($call, $rungUserIds);
        });
    }

    /**
     * @param  string|null  $deviceId  the app's own device id, when it sent one
     * @param  bool  $firstAnswer  true when this accept moved the call from ringing to active
     */
    public function accepted(Call $call, int $byUserId, ?string $deviceId, bool $firstAnswer): void
    {
        $payload = $this->callPayload($call) + ['byUserId' => $byUserId];

        $this->afterCommit(function () use ($call, $payload, $byUserId, $deviceId, $firstAnswer) {
            // The accepting user's other devices stop ringing: "answered elsewhere".
            // Only this user is told which device it was.
            $this->send(CallAccepted::class, [$byUserId], $payload + ['deviceId' => $deviceId]);

            if ($firstAnswer) {
                $this->send(CallAccepted::class, array_diff($this->audience($call), [$byUserId]), $payload);
            }
        });

        $this->participant($call, $byUserId, CallParticipantState::ACCEPTED);
    }

    /**
     * @param  bool  $callOver  true when this decline ended the call
     */
    public function declined(Call $call, int $byUserId, bool $callOver): void
    {
        $payload = $this->callPayload($call) + ['byUserId' => $byUserId];

        $this->afterCommit(function () use ($call, $payload, $byUserId, $callOver) {
            // Always to the decliner (their other devices stop ringing), and to
            // everyone when nobody is left to answer.
            $this->send(CallDeclined::class, $callOver ? array_merge($this->audience($call), [$byUserId]) : [$byUserId], $payload);
        });

        if (! $callOver) {
            $this->participant($call, $byUserId, CallParticipantState::DECLINED);
        }
    }

    public function cancelled(Call $call, ?int $byUserId): void
    {
        $payload = $this->callPayload($call) + ['byUserId' => $byUserId];

        $this->afterCommit(fn () => $this->send(CallCancelled::class, $this->audience($call), $payload));
    }

    /**
     * @param  list<int>|null  $onlyUserIds  null: the whole call was missed. Otherwise the call goes on
     *                                       and only these users stop being rung.
     */
    public function missed(Call $call, ?array $onlyUserIds = null, ?string $reason = null): void
    {
        $payload = $this->callPayload($call) + ['reason' => $reason ?? $call->end_reason];

        $this->afterCommit(function () use ($call, $payload, $onlyUserIds) {
            $audience = $this->audience($call);
            $this->send(
                CallMissed::class,
                $onlyUserIds === null ? $audience : array_intersect($audience, $onlyUserIds),
                $payload,
            );
        });
    }

    public function ended(Call $call, ?int $byUserId): void
    {
        $payload = $this->callPayload($call) + [
            'byUserId' => $byUserId,
            'durationSec' => $call->durationSeconds(),
        ];

        $this->afterCommit(fn () => $this->send(CallEnded::class, $this->audience($call), $payload));
    }

    /** One participant changed while the call goes on. */
    public function participant(Call $call, int $userId, string $state, ?string $reason = null): void
    {
        $payload = [
            'callId' => (int) $call->id,
            'conversationId' => (int) $call->conversation_id,
            'userId' => $userId,
            'state' => $state,
            'reason' => $reason,
            'callState' => $call->state,
            'at' => now()->toIso8601String(),
        ];

        $this->afterCommit(fn () => $this->send(CallParticipantChanged::class, $this->audience($call), $payload));
    }

    /**
     * @return array<string, mixed>
     */
    private function callPayload(Call $call): array
    {
        return [
            'callId' => (int) $call->id,
            'conversationId' => (int) $call->conversation_id,
            'kind' => $call->kind,
            'state' => $call->state,
            'endReason' => $call->end_reason,
            'initiatorUserId' => (int) $call->initiator_user_id,
            'at' => now()->toIso8601String(),
        ];
    }

    /**
     * Who hears about this call: everyone who was rung or joined, as long as
     * they are still in the conversation. Members who were never rung (state
     * invited) hear nothing, so a block is not revealed.
     *
     * @return list<int>
     */
    private function audience(Call $call): array
    {
        $memberIds = ConversationParticipant::query()
            ->where('conversation_id', $call->conversation_id)
            ->pluck('user_id');

        return CallParticipant::query()
            ->where('call_id', $call->id)
            ->where('state', '!=', CallParticipantState::INVITED)
            ->whereIn('user_id', $memberIds)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  class-string  $event
     * @param  array<int, int>  $userIds
     * @param  array<string, mixed>  $payload
     */
    private function send(string $event, array $userIds, array $payload): void
    {
        // Never to a disabled user (3-17): a socket they still hold open hears nothing more.
        $userIds = User::withoutDisabled($userIds);
        if ($userIds === []) {
            return;
        }

        event(new $event($userIds, $payload));
    }

    private function afterCommit(Closure $work): void
    {
        DB::afterCommit(function () use ($work) {
            try {
                $work();
            } catch (Throwable $e) {
                if ($this->rethrowFailures) {
                    throw $e;
                }

                // The call state is saved; the apps catch up with GET /api/calls/{id}.
                report($e);
            }
        });
    }
}
