<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ai\Retrieval\RetrievalSearch;
use App\Services\Ai\Retrieval\RetrievalSources;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * "Find it" search over the caller's own chats (4-03,
 * docs/design/ai-retrieval.md section 4). An internal endpoint for 4-08: no
 * app screen uses it yet. 404 while GOCHA_AI_RETRIEVAL_ENABLED is off.
 * POST, so the question is never in a URL or an access log.
 */
class AiRetrievalController extends Controller
{
    public function search(Request $request, RetrievalSearch $search): JsonResponse
    {
        if (! RetrievalSearch::enabled()) {
            return response()->json(['code' => 'NOT_FOUND', 'message' => 'Not found.'], 404);
        }

        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:300'],
            'conversationId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'senderUserId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'types' => ['sometimes', 'array', 'max:8'],
            'types.*' => ['string', Rule::in(RetrievalSources::indexableTypes())],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:25'],
        ]);

        $found = $search->search($request->user(), $validated['q'], [
            'conversationId' => $validated['conversationId'] ?? null,
            'senderUserId' => $validated['senderUserId'] ?? null,
            'from' => $validated['from'] ?? null,
            'to' => $validated['to'] ?? null,
            'types' => $validated['types'] ?? null,
            'limit' => $validated['limit'] ?? null,
        ]);

        if ($found['mode'] === RetrievalSearch::NO_CONSENT) {
            return response()->json([
                'code' => 'AI_CONSENT_REQUIRED',
                'message' => 'Turn on AI features in Settings to search your chats with Gocha AI.',
            ], 403);
        }

        return response()->json($found);
    }
}
