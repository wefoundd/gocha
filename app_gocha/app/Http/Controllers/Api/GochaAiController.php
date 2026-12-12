<?php

namespace App\Http\Controllers\Api;

use App\Services\Ai\Pipeline\AiConsent;
use App\Http\Controllers\Controller;
use App\Services\GochaAi\FindIt\FindIt;
use App\Services\GochaAi\GochaAiChatService;
use App\Services\GochaAi\Ordering\AiOrdering;
use App\Services\GochaAi\GochaAiRequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class GochaAiController extends Controller
{
    public function __construct(
        private readonly GochaAiChatService $chat,
        private readonly AiConsent $consent,
        private readonly FindIt $findIt,
        private readonly AiOrdering $ordering,
    ) {
    }

    public function chat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:4000'],
            'history' => ['sometimes', 'array', 'max:20'],
            'history.*.role' => ['required_with:history', 'in:user,assistant'],
            'history.*.content' => ['required_with:history', 'string', 'max:4000'],
        ]);

        if (! $this->consent->canTrigger($request->user(), AiConsent::ASSISTANT_CHAT)) {
            return response()->json([
                'code' => 'AI_CONSENT_REQUIRED',
                'message' => 'Turn on AI features in Settings to chat with Gocha AI.',
            ], 403);
        }

        $correlationId = 'gocha-ai-'.Str::uuid()->toString();

        // 4-08 "Find it" and 4-09 AI ordering: each only while its switches are on and
        // this person may use it. Otherwise the shipped path and the shipped response,
        // unchanged. Each adds its own key to the response, and only while it is on.
        $findIt = $this->findIt->availableFor($request->user());
        $ordering = $this->ordering->availableFor($request->user());
        if ($findIt || $ordering) {
            try {
                $answer = $this->chat->replyWithTools(
                    $request->user(),
                    $validated['message'],
                    $validated['history'] ?? [],
                    $correlationId,
                );
            } catch (GochaAiRequestException $e) {
                return response()->json([
                    'code' => 'GOCHA_AI_FAILED',
                    'message' => $e->getMessage(),
                    'correlationId' => $correlationId,
                ], 422);
            } catch (Throwable) {
                return response()->json([
                    'code' => 'GOCHA_AI_UNAVAILABLE',
                    'message' => 'Gocha AI is unavailable right now.',
                    'correlationId' => $correlationId,
                    'retryable' => true,
                ], 503);
            }

            return response()->json([
                'reply' => $answer->text,
                'correlationId' => $correlationId,
            ]
                + ($findIt ? ['findIt' => ['messages' => $answer->messages]] : [])
                + ($ordering ? ['ordering' => ['drafts' => $answer->drafts]] : []));
        }

        try {
            $reply = $this->chat->reply(
                $request->user(),
                $validated['message'],
                $validated['history'] ?? [],
            );
        } catch (RuntimeException $e) {
            return response()->json([
                'code' => 'GOCHA_AI_FAILED',
                'message' => $e->getMessage(),
                'correlationId' => $correlationId,
            ], 422);
        } catch (Throwable) {
            return response()->json([
                'code' => 'GOCHA_AI_UNAVAILABLE',
                'message' => 'Gocha AI is unavailable right now.',
                'correlationId' => $correlationId,
                'retryable' => true,
            ], 503);
        }

        return response()->json([
            'reply' => $reply,
            'correlationId' => $correlationId,
        ]);
    }
}
