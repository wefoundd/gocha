<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ai\Retrieval\RetrievalSearch;
use App\Services\GochaAi\FindIt\FindIt;
use App\Services\GochaAi\FindIt\FindItResults;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The "Find it" section of search (4-08, docs/design/ai-pipeline.md section
 * 15): retrieval over the caller's own chats (RetrievalSearch, 4-03), each
 * result checked again and shaped for the app so it can open the message.
 * No chat model is called; the question is embedded through AiGate as
 * `assistant_chat` (the caller's budget), or keyword search alone.
 *
 * 404 while Find it, the pipeline or retrieval is off, so plain search is
 * unchanged. POST, so the question is never in a URL or an access log.
 */
class FindItController extends Controller
{
    public function search(Request $request, FindIt $findIt, RetrievalSearch $search, FindItResults $results): JsonResponse
    {
        if (! FindIt::enabled()) {
            return response()->json(['code' => 'NOT_FOUND', 'message' => 'Not found.'], 404);
        }

        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:300'],
        ]);

        $user = $request->user();
        if (! $findIt->availableFor($user)) {
            return response()->json([
                'code' => 'AI_CONSENT_REQUIRED',
                'message' => 'Turn on AI features in Settings to search your chats with Gocha AI.',
            ], 403);
        }

        $found = $search->search($user, $validated['q'], [
            'limit' => max(1, min(25, (int) config('gocha.gocha_ai.find_it.search_results', 10))),
        ]);

        $snippets = [];
        foreach ($found['results'] as $row) {
            $snippets[(int) $row['messageId']] = (string) $row['snippet'];
        }

        $cards = [];
        foreach ($results->visible($user, array_keys($snippets), false) as $message) {
            $cards[] = $results->card($user, $message, $snippets[(int) $message->id] ?? null);
        }

        return response()->json([
            'mode' => $found['mode'],
            'results' => $cards,
        ]);
    }
}
