<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CatchUpItemDismissal;
use App\Models\User;
use App\Services\Ai\Pipeline\AiConsent;
use App\Services\CatchUp\Attention\AttentionSignal;
use App\Services\CatchUp\Items\AttentionItemSource;
use App\Services\CatchUp\Items\CatchUpItem;
use App\Services\CatchUp\Items\CatchUpItemVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 4-06: dismiss a Catch Up item, and take that back.
 *
 * POST   /api/catch-up/dismissals  {messageId, signal}
 * DELETE /api/catch-up/dismissals/{messageId}/{signal}
 *
 * `signal` is the item's `dismissKey` from GET /api/catch-up. A reader can
 * only dismiss an item that is in their own Catch Up right now: it comes from
 * one of their briefs and passes the same read-time visibility check. Anything
 * else (another person's item, a message of a chat they are not in, a message
 * that does not exist, the switch off) is the same 404, so the route tells
 * nothing about messages the reader cannot see.
 */
class CatchUpDismissalController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        [$messageId, $key] = $this->target($request->input('messageId'), $request->input('signal'));
        $user = $request->user();
        $item = $this->findOwnItem($user, $messageId, $key);
        abort_if($item === null, 404);

        CatchUpItemDismissal::query()->firstOrCreate([
            'user_id' => $user->id,
            'message_id' => $item->messageId,
            'signal' => $key,
        ], [
            'conversation_id' => $item->conversationId,
        ]);

        return response()->json(['dismissed' => true, 'messageId' => (string) $item->messageId, 'signal' => $key]);
    }

    public function destroy(Request $request, string $messageId, string $signal): JsonResponse
    {
        [$messageId, $key] = $this->target($messageId, $signal);
        $this->abortUnlessAvailable($request->user());

        // Only the reader's own row; one that is not there is a 404 like any other.
        $deleted = CatchUpItemDismissal::query()
            ->where('user_id', $request->user()->id)
            ->where('message_id', $messageId)
            ->where('signal', $key)
            ->delete();
        abort_if($deleted === 0, 404);

        return response()->json(['dismissed' => false, 'messageId' => (string) $messageId, 'signal' => $key]);
    }

    /** @return array{0: int, 1: string} */
    private function target(mixed $messageId, mixed $signal): array
    {
        abort_unless(AttentionSignal::enabled(), 404);
        abort_unless((is_int($messageId) || (is_string($messageId) && preg_match('/^[1-9]\d{0,17}$/', $messageId) === 1))
            && (int) $messageId > 0
            && AttentionSignal::isDismissKey($signal), 404);

        return [(int) $messageId, (string) $signal];
    }

    private function abortUnlessAvailable(User $user): void
    {
        abort_unless(app(AiConsent::class)->canShowOutputTo($user, AiConsent::CATCH_UP), 404);
    }

    private function findOwnItem(User $user, int $messageId, string $key): ?CatchUpItem
    {
        $this->abortUnlessAvailable($user);

        $source = app(AttentionItemSource::class);
        $items = app(CatchUpItemVisibility::class)->filter(
            $user,
            $source->candidatesFor($user, CatchUpController::briefsOf($user)),
        );
        foreach ($items as $item) {
            if ($item->messageId === $messageId && $item->dismissKey() === $key) {
                return $item;
            }
        }

        return null;
    }
}
