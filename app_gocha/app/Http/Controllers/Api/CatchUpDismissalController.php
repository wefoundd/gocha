<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CatchUpItemDismissal;
use App\Models\Message;
use App\Models\User;
use App\Services\Ai\Pipeline\AiConsent;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\CatchUp\Attention\AttentionSignal;
use App\Services\CatchUp\Items\AttentionItemSource;
use App\Services\CatchUp\Items\CatchUpItem;
use App\Services\CatchUp\Items\CatchUpItemVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
 * that does not exist, the switch off, a reader below consent version 2) is
 * the same 404, so the route tells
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
        $senderId = (int) Message::query()->whereKey($item->messageId)->value('sender_user_id');

        // Like every other consent write (4-02): asked again from the database with the
        // reader's and the sender's rows locked, so a withdrawal waits for this row and
        // its purge (which runs after that commit, up to the withdrawal time) deletes it.
        // A row written after a withdrawal is never left behind.
        $stored = DB::transaction(function () use ($user, $item, $key, $senderId) {
            $consent = app(AiConsent::class);
            if ($senderId === 0
                || ! $consent->stillAllowsContentOf([(int) $user->id, $senderId], AiConsent::CATCH_UP, lock: true)
                || ! $consent->stillAllows((int) $user->id, AiFeature::ATTENTION)) {
                return false;
            }

            // Twice at once (a double tap, two devices) is the same success, not a 500.
            CatchUpItemDismissal::query()->insertOrIgnore([
                'user_id' => $user->id,
                'conversation_id' => $item->conversationId,
                'message_id' => $item->messageId,
                'signal' => $key,
                'created_at' => now(),
            ]);

            return true;
        });
        abort_unless($stored, 404);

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

    /**
     * Catch Up output, and (PR #122 review) detection on for this reader: a
     * reader below consent version 2 gets the 4-05 response and nothing to
     * dismiss or take back.
     */
    private function abortUnlessAvailable(User $user): void
    {
        abort_unless(app(AiConsent::class)->canShowOutputTo($user, AiConsent::CATCH_UP)
            && app(AttentionItemSource::class)->activeFor($user), 404);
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
