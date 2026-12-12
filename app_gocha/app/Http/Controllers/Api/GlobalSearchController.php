<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Profile\DiscoverableUserSearch;
use App\Support\ConversationType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class GlobalSearchController extends Controller
{
    public function __construct(
        private readonly DiscoverableUserSearch $discoverableUserSearch,
    ) {}

    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        $user = $request->user();
        $needle = $validated['q'];
        $needleLower = mb_strtolower($needle);

        // People blocked in either direction never appear in search.
        $hidden = UserBlock::hiddenUserIdsFor((int) $user->id);

        $contacts = $this->searchContacts($user, $needle, $needleLower, $hidden);
        $contactUserIds = $contacts->pluck('userId')->all();

        $messages = $this->searchMessages($user, $needle, $hidden);
        $people = $this->searchDiscoverablePeople($user, $needle, array_merge($contactUserIds, $hidden));

        return response()->json([
            'contacts' => $contacts->values(),
            'messages' => $messages->values(),
            'people' => $people->values(),
        ]);
    }

    /** @return Collection<int, array<string, mixed>> */
    /**
     * @param  array<int, int>  $hidden
     */
    private function searchContacts(User $user, string $needle, string $needleLower, array $hidden): Collection
    {
        return Conversation::query()
            ->where('type', ConversationType::DM)
            // Business threads (3-02) are not contacts; they show in the chat list.
            ->personal()
            ->whereHas('participantRows', fn ($query) => $query->where('user_id', $user->id))
            ->with(['participants', 'participantRows'])
            ->get()
            ->map(function (Conversation $conversation) use ($user) {
                $other = $conversation->otherParticipant($user);
                if (! $other) {
                    return null;
                }

                return ['conversation' => $conversation, 'other' => $other];
            })
            ->filter()
            ->reject(fn (array $row) => in_array((int) $row['other']->id, $hidden, true))
            ->filter(function (array $row) use ($needle, $needleLower) {
                $other = $row['other'];

                if (str_contains(mb_strtolower($other->publicDisplayName()), $needleLower)) {
                    return true;
                }

                if ($other->username && str_contains(mb_strtolower($other->username), $needleLower)) {
                    return true;
                }

                if ($other->email && str_contains(mb_strtolower($other->email), $needleLower)) {
                    return true;
                }

                return $other->phone && str_contains($other->phone, $needle);
            })
            ->take(20)
            ->map(fn (array $row) => [
                'conversationId' => $row['conversation']->id,
                'userId' => $row['other']->id,
                'displayName' => $row['other']->publicDisplayName(),
                'username' => $row['other']->username,
                'avatarUrl' => $row['other']->avatarUrl(),
            ])
            ->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    /**
     * @param  array<int, int>  $hidden
     */
    private function searchMessages(User $user, string $needle, array $hidden): Collection
    {
        return Message::query()
            ->whereIn('type', ['text', 'emoji'])
            ->where('body', 'like', '%'.$needle.'%')
            // Deleted for everyone keeps its body on the row; deleted for me is a hide row.
            ->whereNull('deleted_at')
            ->whereDoesntHave('hides', fn ($query) => $query->where('user_id', $user->id))
            ->when($hidden !== [], fn ($query) => $query->whereNotIn('sender_user_id', $hidden))
            ->whereHas('conversation', function ($query) use ($user) {
                $query->listedFor($user);
            })
            ->with(['conversation.participants', 'conversation.participantRows'])
            ->orderByDesc('created_at')
            ->limit(30)
            ->get()
            ->map(function (Message $message) use ($user) {
                $conversation = $message->conversation;
                $conversationName = $conversation?->displayNameFor($user) ?? 'Conversation';

                return [
                    'id' => (string) $message->id,
                    'conversationId' => $conversation?->id,
                    'conversationName' => $conversationName,
                    'text' => $message->body,
                    'sentAt' => $message->created_at?->toIso8601String(),
                    'senderUserId' => (int) $message->sender_user_id,
                    'isOutgoing' => $message->sender_user_id === $user->id,
                ];
            })
            ->values();
    }

    /**
     * @param  list<int>  $excludeUserIds
     * @return Collection<int, array<string, mixed>>
     */
    private function searchDiscoverablePeople(User $user, string $needle, array $excludeUserIds): Collection
    {
        return $this->discoverableUserSearch
            ->search($user, $needle, $excludeUserIds)
            ->map(fn (User $match) => $match->toPublicProfilePayload())
            ->values();
    }
}
