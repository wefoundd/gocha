<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Services\SuggestedReplies\SuggestedReplyService;
use App\Support\CorrelationId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 4-07 suggested replies (docs/design/ai-pipeline.md section 16).
 *
 * GET    /api/conversations/{conversation}/suggested-replies
 *        {suggestions: [{id, text}], messageId} for the reader's newest open
 *        question in the chat; an empty list when there is none.
 * DELETE /api/conversations/{conversation}/suggested-replies
 *        the reader hides them for that question.
 *
 * Reading may make them (one model call, only for a chat 4-06 flagged). It
 * never sends anything: the app sends the option the reader tapped through
 * POST /api/conversations/{id}/messages, like typed text.
 *
 * The switch off, a reader who has not agreed to the wording the feature
 * needs, and a chat the reader may not open are the same 404.
 */
class SuggestedReplyController extends Controller
{
    public function show(Request $request, Conversation $conversation, SuggestedReplyService $replies): JsonResponse
    {
        $this->abortUnlessAvailable($request, $conversation, $replies);

        $found = $replies->suggestionsFor($request->user(), $conversation, CorrelationId::current());
        if ($found === null || $found['options'] === []) {
            return response()->json(['suggestions' => [], 'messageId' => null]);
        }

        return response()->json([
            'suggestions' => array_map(
                fn (int $index, string $text) => ['id' => $found['id'].':'.$index, 'text' => $text],
                array_keys($found['options']),
                $found['options'],
            ),
            'messageId' => (string) $found['messageId'],
        ]);
    }

    public function destroy(Request $request, Conversation $conversation, SuggestedReplyService $replies): JsonResponse
    {
        $this->abortUnlessAvailable($request, $conversation, $replies);
        abort_unless($replies->dismiss($request->user(), $conversation), 404);

        return response()->json(['dismissed' => true]);
    }

    private function abortUnlessAvailable(Request $request, Conversation $conversation, SuggestedReplyService $replies): void
    {
        // The one access rule: a participant row, and a broadcast list only for its owner.
        abort_unless($replies->availableTo($request->user()) && $conversation->allowsParticipant($request->user()), 404);
    }
}
