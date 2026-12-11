<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Calls\CallPayloadFactory;
use App\Services\Calls\CallService;
use App\Services\Push\PushTokenRegistry;
use App\Support\CallKind;
use App\Support\CallParticipantState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Call signalling (docs/design/calls-backend.md, section 4). The rules live
 * in CallService; this class checks who is asking and shapes the answers.
 * Route model binding is not scoped, so every action checks membership itself.
 */
class CallController extends Controller
{
    private const HISTORY_DEFAULT_LIMIT = 30;

    public function __construct(
        private readonly CallService $calls,
        private readonly CallPayloadFactory $payloads,
        private readonly PushTokenRegistry $devices,
    ) {}

    /** POST /api/conversations/{conversation}/calls */
    public function start(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->authorizeParticipant($user, $conversation);

        $validated = $request->validate([
            'kind' => ['sometimes', 'string', Rule::in(CallKind::all())],
        ]);

        $call = $this->calls->start(
            $conversation,
            $user,
            $validated['kind'] ?? CallKind::AUDIO,
            $this->device($request),
            $this->e2eeCapable($request),
        );

        return response()->json([
            'call' => $this->payloads->make($call, $user),
            // Null when nobody could be rung (everyone busy): the call is already over.
            'join' => $call->isLive() ? $this->calls->joinToken($call, $user)->toPayload() : null,
        ], 201);
    }

    /** POST /api/calls/{call}/accept */
    public function accept(Request $request, Call $call): JsonResponse
    {
        $user = $request->user();
        $call = $this->calls->accept($call, $user, $this->device($request), $this->e2eeCapable($request));

        return response()->json([
            'call' => $this->payloads->make($call, $user),
            'join' => $this->calls->joinToken($call, $user)->toPayload(),
        ]);
    }

    /** POST /api/calls/{call}/decline */
    public function decline(Request $request, Call $call): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'call' => $this->payloads->make($this->calls->decline($call, $user), $user),
        ]);
    }

    /** POST /api/calls/{call}/cancel */
    public function cancel(Request $request, Call $call): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'call' => $this->payloads->make($this->calls->cancel($call, $user), $user),
        ]);
    }

    /** POST /api/calls/{call}/leave */
    public function leave(Request $request, Call $call): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'call' => $this->payloads->make($this->calls->leave($call, $user), $user),
        ]);
    }

    /** POST /api/calls/{call}/token: a new join token after a dropped connection. */
    public function token(Request $request, Call $call): JsonResponse
    {
        $user = $request->user();
        $call = $this->calls->rejoin($call, $user, $this->device($request), $this->e2eeCapable($request));

        return response()->json([
            'call' => $this->payloads->make($call, $user),
            'join' => $this->calls->joinToken($call, $user)->toPayload(),
        ]);
    }

    /** GET /api/calls/{call} */
    public function show(Request $request, Call $call): JsonResponse
    {
        $user = $request->user();
        $this->authorizeParticipant($user, $call->conversation()->firstOrFail());

        return response()->json([
            'call' => $this->payloads->make($call, $user),
        ]);
    }

    /** GET /api/conversations/{conversation}/calls/active */
    public function active(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->authorizeParticipant($user, $conversation);

        $call = $this->calls->activeIn($conversation);

        return response()->json([
            'call' => $call !== null ? $this->payloads->make($call, $user) : null,
        ]);
    }

    /**
     * GET /api/calls: the caller's call history, newest first. Calls the user
     * was rung for or took part in, in chats they are still a member of.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'cursor' => ['sometimes', 'string', 'max:64'],
        ]);
        $limit = (int) ($validated['limit'] ?? self::HISTORY_DEFAULT_LIMIT);

        $beforeId = null;
        if (isset($validated['cursor'])) {
            $beforeId = $this->decodeCursor($validated['cursor']);
            if ($beforeId === null) {
                return response()->json([
                    'code' => 'INVALID_CURSOR',
                    'message' => 'That page is no longer available. Load the list again.',
                ], 422);
            }
        }

        $calls = Call::query()
            ->whereHas('participants', fn ($rows) => $rows
                ->where('user_id', $user->id)
                ->where('state', '!=', CallParticipantState::INVITED))
            ->whereHas('conversation', fn ($conversations) => $conversations->listedFor($user))
            ->when($beforeId !== null, fn ($query) => $query->where('id', '<', $beforeId))
            ->with('participants.user')
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $calls->count() > $limit;
        $calls = $calls->take($limit)->values();
        $last = $calls->last();

        return response()->json([
            'calls' => $calls->map(fn (Call $call) => $this->payloads->make($call, $user))->all(),
            'paging' => [
                'limit' => $limit,
                'hasMore' => $hasMore,
                'nextCursor' => $hasMore && $last ? $this->encodeCursor((int) $last->id) : null,
            ],
        ]);
    }

    /** Same rule as the chat endpoints (ConversationController::authorizeParticipant). */
    private function authorizeParticipant(User $user, Conversation $conversation): void
    {
        if (! $conversation->allowsParticipant($user)) {
            abort(403, 'You are not a participant in this conversation.');
        }
    }

    private function device(Request $request): string
    {
        return CallService::deviceKey(
            $this->devices->deviceIdFrom($request),
            $this->devices->accessTokenIdFrom($request),
        );
    }

    /** New app builds send `X-Gocha-Call-E2EE: 1`: they can join an encrypted call. */
    private function e2eeCapable(Request $request): bool
    {
        return $request->header('X-Gocha-Call-E2EE') === '1';
    }

    private function encodeCursor(int $id): string
    {
        return rtrim(strtr(base64_encode((string) json_encode(['id' => $id])), '+/', '-_'), '=');
    }

    private function decodeCursor(string $cursor): ?int
    {
        $decoded = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);

        return is_array($decoded) && is_int($decoded['id'] ?? null) && $decoded['id'] > 0 ? $decoded['id'] : null;
    }
}
