<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Services\SuggestedReplies\SuggestedReplyService;
use App\Support\CorrelationId;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 4-07 suggested replies (docs/design/ai-pipeline.md section 17).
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
 * 404s: the switch off, or a reader who has not agreed to the wording the
 * feature needs, answer `{"code": "SUGGESTED_REPLIES_OFF"}` (the app stops
 * asking on this account for a while); a chat the reader may not open, or
 * nothing to hide, is a plain 404 (the app stops asking for that chat only).
 * Neither tells anything about the chat: the code depends only on the switch
 * and the reader's own consent.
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

    public const OFF_CODE = 'SUGGESTED_REPLIES_OFF';

    private function abortUnlessAvailable(Request $request, Conversation $conversation, SuggestedReplyService $replies): void
    {
        if (! $replies->availableTo($request->user())) {
            throw new HttpResponseException(response()->json([
                'code' => self::OFF_CODE,
                'message' => 'Suggested replies are not available.',
            ], 404));
        }
        // The one access rule: a participant row, and a broadcast list only for its owner.
        abort_unless($conversation->allowsParticipant($request->user()), 404);
    }
}
