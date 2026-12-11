<?php

namespace Tests\Support;

use App\Events\Calls\CallAccepted;
use App\Events\Calls\CallCancelled;
use App\Events\Calls\CallDeclined;
use App\Events\Calls\CallEnded;
use App\Events\Calls\CallMissed;
use App\Events\Calls\CallParticipantChanged;
use App\Events\Calls\CallRinging;
use App\Events\Chat\UserChannelEvent;
use App\Models\Call;
use App\Models\CallParticipant;
use App\Models\User;
use App\Services\Calls\CallMediaProvider;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/** Shared set-up for the call tests: calls on, a LiveKit provider with test keys, chats and requests. */
trait InteractsWithCalls
{
    protected const LIVEKIT_KEY = 'APItestkey';

    // Not a real secret: any string of 32+ characters works for HS256 in tests.
    protected const LIVEKIT_SECRET = 'test-only-livekit-secret-0123456789abcdef';

    protected function enableCalls(string $provider = 'livekit'): void
    {
        config([
            'gocha.calls.enabled' => true,
            'gocha.calls.provider' => $provider,
            // Whatever a local .env says: the encryption tests turn it on themselves.
            'gocha.calls.e2ee' => false,
            'gocha.calls.livekit.url' => 'wss://calls.example.test',
            'gocha.calls.livekit.api_key' => self::LIVEKIT_KEY,
            'gocha.calls.livekit.api_secret' => self::LIVEKIT_SECRET,
        ]);
        $this->app->forgetInstance(CallMediaProvider::class);
        // The LiveKit RoomService: answered here, never sent. A test can answer one method
        // itself through $roomServiceAnswers. ListParticipants (the sweep's reconcile)
        // answers "unavailable" by default, so a test about something else is not changed by it.
        Http::fake(['calls.example.test/*' => function ($request) {
            $method = (string) str($request->url())->afterLast('/');
            if (isset($this->roomServiceAnswers[$method])) {
                return ($this->roomServiceAnswers[$method])($request);
            }

            return $method === 'ListParticipants'
                ? Http::response(['code' => 'unavailable', 'msg' => 'not faked'], 503)
                : Http::response([], 200);
        }]);
    }

    /** @var array<string, Closure> RoomService method => fn ($request) => Http::response(...) */
    protected array $roomServiceAnswers = [];

    /** @return list<string> the RoomService methods called, in order */
    protected function roomServiceCalls(): array
    {
        return Http::recorded()
            ->map(fn (array $pair) => (string) str($pair[0]->url())->afterLast('/'))
            ->values()
            ->all();
    }

    /** @return array{0: User, 1: User, 2: int} */
    protected function directChat(): array
    {
        $alice = User::factory()->create(['name' => 'Alice Caller']);
        $bob = User::factory()->create(['name' => 'Bob Callee']);

        $conversationId = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $bob->id,
        ])->json('conversation.id');

        return [$alice, $bob, $conversationId];
    }

    /** @return array{0: User, 1: User, 2: User, 3: int} */
    protected function groupChat(): array
    {
        $alice = User::factory()->create(['name' => 'Alice Caller']);
        $bob = User::factory()->create(['name' => 'Bob Member']);
        $carol = User::factory()->create(['name' => 'Carol Member']);

        $conversationId = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Neighbours',
            'participantUserIds' => [$bob->id, $carol->id],
        ])->json('conversation.id');

        return [$alice, $bob, $carol, $conversationId];
    }

    /** A request as $user from one device. Default headers stick to the test case, so they are reset each time. */
    protected function asUser(User $user, ?string $deviceId = null): static
    {
        $this->flushHeaders();
        if ($deviceId !== null) {
            $this->withHeader('X-Gocha-Device-Id', $deviceId);
        }

        return $this->actingAs($user);
    }

    protected function startCall(User $caller, int $conversationId, string $kind = 'audio', ?string $deviceId = 'device-caller-01'): TestResponse
    {
        return $this->asUser($caller, $deviceId)->postJson("/api/conversations/{$conversationId}/calls", ['kind' => $kind]);
    }

    protected function callAction(User $user, int $callId, string $action, ?string $deviceId = null): TestResponse
    {
        return $this->asUser($user, $deviceId)->postJson("/api/calls/{$callId}/{$action}");
    }

    protected function participantOf(int $callId, User $user): ?CallParticipant
    {
        return CallParticipant::query()->where('call_id', $callId)->where('user_id', $user->id)->first();
    }

    protected function callState(int $callId): string
    {
        return (string) Call::query()->whereKey($callId)->value('state');
    }

    protected function fakeCallEvents(): void
    {
        // Only the call events: faking everything would also switch off model events.
        Event::fake([
            CallRinging::class,
            CallAccepted::class,
            CallDeclined::class,
            CallCancelled::class,
            CallMissed::class,
            CallEnded::class,
            CallParticipantChanged::class,
        ]);
    }

    /**
     * @param  class-string  $event
     * @return Collection<int, UserChannelEvent>
     */
    protected function sentCallEvents(string $event)
    {
        return Event::dispatched($event)->map(fn (array $args) => $args[0])->values();
    }

    /**
     * @param  class-string  $event
     * @return list<int>
     */
    protected function callEventRecipients(string $event): array
    {
        return $this->sentCallEvents($event)
            ->flatMap(fn ($sent) => $sent->userIds)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }
}
