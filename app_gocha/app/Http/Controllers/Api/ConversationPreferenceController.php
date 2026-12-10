<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Services\Chat\ChatRealtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * A user's own flags for one conversation: muted, hidden, locked (1A-09).
 * They are read with the conversation list and written here.
 */
class ConversationPreferenceController extends Controller
{
    public function __construct(private readonly ChatRealtime $realtime) {}

    /**
     * Set any of the flags. The body states the wanted end state, so sending
     * the same request again changes nothing and sends no event.
     */
    public function update(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        if (! $conversation->allowsParticipant($user)) {
            abort(403, 'You are not a participant in this conversation.');
        }

        $validated = $request->validate([
            'muted' => ['sometimes', 'boolean'],
            'mutedUntil' => ['sometimes', 'nullable', 'date'],
            'hidden' => ['sometimes', 'boolean'],
            'locked' => ['sometimes', 'boolean'],
            // The chat lock PIN stays on the device. Refuse it loudly so a client
            // bug can never put one in the database.
            'pin' => ['prohibited'],
            'lockPin' => ['prohibited'],
            'chatLockPin' => ['prohibited'],
            'hiddenChatsPin' => ['prohibited'],
        ]);

        $row = ConversationParticipant::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $before = $row->chatFlags();

        if (array_key_exists('muted', $validated) || array_key_exists('mutedUntil', $validated)) {
            $until = isset($validated['mutedUntil']) ? Carbon::parse($validated['mutedUntil']) : null;
            // "muted: true" alone mutes for good; an end time alone mutes until then.
            $muted = array_key_exists('muted', $validated) ? (bool) $validated['muted'] : $until !== null;
            $row->is_muted = $muted;
            $row->muted_until = $muted ? $until : null;
        }
        if (array_key_exists('hidden', $validated)) {
            $row->is_hidden = (bool) $validated['hidden'];
        }
        if (array_key_exists('locked', $validated)) {
            $row->is_locked = (bool) $validated['locked'];
        }

        if ($row->isDirty()) {
            // The flags are not chat activity: leave updated_at alone.
            $row->timestamps = false;
            $row->save();
        }

        $after = $row->chatFlags();
        if ($after !== $before) {
            // Only this user's other devices care; nobody else may learn about it.
            $this->realtime->conversationChanged($conversation, 'preferences', [(int) $user->id]);
        }

        return response()->json([
            'preferences' => ['conversationId' => (int) $conversation->id, ...$after],
        ]);
    }
}
