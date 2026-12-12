<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessListing;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use App\Rules\SniffedUpload;
use App\Services\Business\BusinessChatService;
use App\Services\Chat\BroadcastDeliveryService;
use App\Services\Chat\ChatMediaMessageService;
use App\Services\Chat\ChatRealtime;
use App\Services\Chat\ChatTypingService;
use App\Services\Chat\ChatUploadInspector;
use App\Services\Chat\GroupPostService;
use App\Services\Chat\MessageDeletionService;
use App\Services\Chat\MessagePayloadFactory;
use App\Services\Chat\MessageSequencer;
use App\Services\Chat\VoiceTranscriptionService;
use App\Services\Locale\MessageTranslationService;
use App\Services\Locale\TranslationBudget;
use App\Services\Status\StatusService;
use App\Services\SuggestedReplies\SuggestedReplyService;
use App\Support\ConversationType;
use App\Support\MessagePreview;
use App\Support\MessageType;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ConversationController extends Controller
{
    public function __construct(
        private readonly MessageTranslationService $translations,
        private readonly StatusService $statuses,
        private readonly GroupPostService $groupPosts,
        private readonly ChatTypingService $typing,
        private readonly MessageDeletionService $messageDeletion,
        private readonly ChatMediaMessageService $mediaMessages,
        private readonly ChatUploadInspector $uploadInspector,
        private readonly BroadcastDeliveryService $broadcasts,
        private readonly MessagePayloadFactory $messagePayloads,
        private readonly ChatRealtime $realtime,
        private readonly VoiceTranscriptionService $voiceTranscripts,
        private readonly BusinessChatService $businessChats,
    ) {}

    private const MESSAGES_LEGACY_LIMIT = 200;

    private const MESSAGES_DEFAULT_LIMIT = 50;

    private const CONVERSATIONS_DEFAULT_LIMIT = 30;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        // Shipped builds send no params and get the full list in the original shape.
        $paginated = $request->hasAny(['limit', 'cursor']);
        $cursor = null;
        $limit = self::CONVERSATIONS_DEFAULT_LIMIT;
        if ($paginated) {
            $validated = $request->validate([
                'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
                'cursor' => ['sometimes', 'string', 'max:200'],
            ]);
            $limit = (int) ($validated['limit'] ?? self::CONVERSATIONS_DEFAULT_LIMIT);
            if (isset($validated['cursor'])) {
                $cursor = $this->decodeConversationCursor($validated['cursor']);
                if ($cursor === null) {
                    return response()->json([
                        'code' => 'INVALID_CURSOR',
                        'message' => 'That page is no longer available. Load the list again.',
                    ], 422);
                }
            }
        }

        $this->markIncomingMessagesDelivered($user);

        $query = Conversation::query()
            ->listedFor($user)
            ->with(['participants', 'participantRows', 'businessListing']);

        $hasMore = false;
        if ($paginated) {
            // Same order as the unpaged list: chats with messages first (newest first),
            // then chats with no message yet by last update. The id only breaks ties.
            if ($cursor !== null) {
                $query->where(function ($page) use ($cursor) {
                    $olderUpdate = function ($inner) use ($cursor) {
                        $inner->where('conversations.updated_at', '<', $cursor['updatedAt'])
                            ->orWhere(function ($tie) use ($cursor) {
                                $tie->where('conversations.updated_at', $cursor['updatedAt'])
                                    ->where('conversations.id', '<', $cursor['id']);
                            });
                    };

                    if ($cursor['lastMessageAt'] === null) {
                        $page->whereNull('conversations.last_message_at')->where($olderUpdate);

                        return;
                    }

                    $page->whereNull('conversations.last_message_at')
                        ->orWhere('conversations.last_message_at', '<', $cursor['lastMessageAt'])
                        ->orWhere(function ($same) use ($cursor, $olderUpdate) {
                            $same->where('conversations.last_message_at', $cursor['lastMessageAt'])
                                ->where($olderUpdate);
                        });
                });
            }

            $conversations = $query
                ->orderByRaw('CASE WHEN conversations.last_message_at IS NULL THEN 1 ELSE 0 END')
                ->orderByDesc('conversations.last_message_at')
                ->orderByDesc('conversations.updated_at')
                ->orderByDesc('conversations.id')
                ->limit($limit + 1)
                ->get();

            $hasMore = $conversations->count() > $limit;
            $conversations = $conversations->take($limit)->values();
        } else {
            $conversations = $query
                ->orderByDesc('last_message_at')
                ->orderByDesc('updated_at')
                ->get();
        }

        $lastOnPage = $conversations->last();

        $otherIds = $conversations
            ->filter(fn (Conversation $conversation) => $conversation->isDirectMessage())
            ->map(fn (Conversation $conversation) => $conversation->otherParticipant($user)?->id)
            ->filter()
            ->values();
        $statusFlags = $this->statuses->summariesForUsers($user, $otherIds);
        $this->preloadLatestIncoming($conversations, $user);

        $conversations = $conversations
            ->map(fn (Conversation $conversation) => $this->toConversationPayload($conversation, $user, $statusFlags))
            ->values()
            ->all();
        $conversations = $this->withSuggestedReplyFlags($user, $conversations);
        // Laravel keeps the controller instance on the route; never reuse this in a later request.
        $this->latestIncoming = [];

        if (! $paginated) {
            return response()->json(['conversations' => $conversations]);
        }

        return response()->json([
            'conversations' => $conversations,
            'paging' => [
                'limit' => $limit,
                'hasMore' => $hasMore,
                'nextCursor' => $hasMore && $lastOnPage ? $this->encodeConversationCursor($lastOnPage) : null,
            ],
        ]);
    }

    public function show(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->authorizeParticipant($user, $conversation);
        $conversation->load(['participants', 'participantRows']);

        return response()->json([
            'conversation' => $this->withSuggestedReplyFlags($user, [$this->toConversationPayload(
                $conversation,
                $user,
                $this->statusFlagsFor($user, $conversation),
            )])[0],
        ]);
    }

    /**
     * 4-07 (docs/design/ai-pipeline.md section 17): `suggestedReplies` true on
     * the chats where the app may ask for suggested replies (an open question
     * for the reader), false on the others. Only while the feature is
     * available to the reader; otherwise the field is absent and the rows are
     * exactly as before. The read checks everything again.
     *
     * @param  list<array<string, mixed>>  $payloads
     * @return list<array<string, mixed>>
     */
    private function withSuggestedReplyFlags(User $user, array $payloads): array
    {
        $replies = app(SuggestedReplyService::class);
        if ($payloads === [] || ! $replies->availableTo($user)) {
            return $payloads;
        }

        $flagged = array_flip($replies->flaggedConversationIds($user, array_map(fn (array $row) => (int) $row['id'], $payloads)));

        return array_map(function (array $row) use ($flagged) {
            $row['suggestedReplies'] = isset($flagged[(int) $row['id']]);

            return $row;
        }, $payloads);
    }

    public function inboxUnread(Request $request): JsonResponse
    {
        $user = $request->user();
        $unreadMessages = (int) ConversationParticipant::query()
            ->where('user_id', $user->id)
            ->whereHas('conversation', fn ($query) => $query->listedFor($user))
            ->sum('unread_count');
        $unreadConversations = (int) ConversationParticipant::query()
            ->where('user_id', $user->id)
            ->where('unread_count', '>', 0)
            ->whereHas('conversation', fn ($query) => $query->listedFor($user))
            ->count();

        return response()->json([
            'unreadMessages' => $unreadMessages,
            'unreadConversations' => $unreadConversations,
            'hasUnread' => $unreadMessages > 0,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $type = $request->input('type', ConversationType::DM);
        if ($type === ConversationType::GROUP || $type === ConversationType::BROADCAST) {
            return $this->storeNamedConversation($request, (string) $type);
        }

        $validated = $request->validate([
            'participantUserId' => ['required', 'integer', 'exists:users,id'],
        ]);

        $user = $request->user();
        $otherUserId = (int) $validated['participantUserId'];

        if ($otherUserId === $user->id) {
            return response()->json([
                'code' => 'INVALID_PARTICIPANT',
                'message' => 'You cannot start a conversation with yourself.',
            ], 422);
        }

        $existing = $this->findDirectConversation($user->id, $otherUserId);
        if ($existing) {
            $existing->load(['participants', 'participantRows']);

            return response()->json([
                'conversation' => $this->toConversationPayload($existing, $user, $this->statusFlagsFor($user, $existing)),
            ]);
        }

        if (UserBlock::existsBetween($user->id, $otherUserId)) {
            return $this->blockedResponse();
        }

        $otherUser = User::query()->findOrFail($otherUserId);

        $conversation = DB::transaction(function () use ($user, $otherUser) {
            $conversation = Conversation::query()->create([
                'type' => ConversationType::DM,
            ]);

            ConversationParticipant::query()->create([
                'conversation_id' => $conversation->id,
                'user_id' => $user->id,
            ]);

            ConversationParticipant::query()->create([
                'conversation_id' => $conversation->id,
                'user_id' => $otherUser->id,
            ]);

            return $conversation;
        });

        $conversation->load(['participants', 'participantRows']);
        $this->realtime->conversationChanged($conversation, 'created');

        return response()->json([
            'conversation' => $this->toConversationPayload($conversation, $user, $this->statusFlagsFor($user, $conversation)),
        ], 201);
    }

    /**
     * Start or reopen the caller's chat with a business (3-02). 201 when a new
     * thread was made, 200 when the existing one is returned.
     */
    public function startBusiness(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $user = $request->user();
        ['conversation' => $conversation, 'created' => $created] = $this->businessChats->start($user, $businessListing);

        $conversation->load(['participants', 'participantRows', 'businessListing']);
        if ($created) {
            $this->realtime->conversationChanged($conversation, 'created');
        }

        return response()->json([
            'conversation' => $this->toConversationPayload($conversation, $user),
        ], $created ? 201 : 200);
    }

    public function messages(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->authorizeParticipant($user, $conversation);

        // Cursor mode (docs/design/realtime.md, section 5). Shipped builds send none of
        // these and keep the original response shape.
        $validated = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'before' => ['sometimes', 'integer', 'min:1', 'prohibits:after'],
            'after' => ['sometimes', 'integer', 'min:0', 'prohibits:before'],
        ]);
        $cursorMode = $validated !== [];

        $this->markIncomingMessagesDelivered($user, $conversation);

        $budget = new TranslationBudget;
        $blocked = $this->blockedUserIdsFor($user);
        $query = $this->visibleMessagesQuery($conversation, $user)
            ->when($blocked !== [], fn ($query) => $query->whereNotIn('sender_user_id', $blocked))
            ->with(['responses.user', 'sender', 'transcript', ...Message::COMMERCE_RELATIONS]);

        if (! $cursorMode) {
            // The newest messages, oldest first.
            $messages = $query
                ->orderByDesc('id')
                ->limit(self::MESSAGES_LEGACY_LIMIT)
                ->get()
                ->reverse()
                ->map(fn (Message $message) => $this->toMessagePayload($message, $user, $budget))
                ->values();

            return response()->json(['messages' => $messages]);
        }

        $limit = (int) ($validated['limit'] ?? self::MESSAGES_DEFAULT_LIMIT);

        // attempt() only looks at the schema after a query has failed, so a normal
        // cursor request pays nothing to learn that the sequence columns exist.
        $page = app(MessageSequencer::class)->attempt(function () use ($query, $validated, $limit) {
            $query->whereNotNull('sequence');

            if (array_key_exists('after', $validated)) {
                // Catch-up: the oldest messages newer than the cursor.
                $rows = $query
                    ->where('sequence', '>', (int) $validated['after'])
                    ->orderBy('sequence')
                    ->limit($limit + 1)
                    ->get();

                return ['after', $rows->count() > $limit, $rows->take($limit)->values()];
            }

            // Newest page, or the page just older than the cursor.
            $rows = $query
                ->when(isset($validated['before']), fn ($inner) => $inner->where('sequence', '<', (int) $validated['before']))
                ->orderByDesc('sequence')
                ->limit($limit + 1)
                ->get();

            return ['before', $rows->count() > $limit, $rows->take($limit)->reverse()->values()];
        });

        if ($page === null) {
            // New code is live but the sequence migration has not run yet.
            return response()->json([
                'code' => 'SYNC_UNAVAILABLE',
                'message' => 'Message sync is not ready yet. Try again shortly.',
                'retryable' => true,
            ], 503);
        }

        [$direction, $hasMore, $rows] = $page;

        return response()->json([
            'messages' => $rows
                ->map(fn (Message $message) => $this->toMessagePayload($message, $user, $budget))
                ->values(),
            'paging' => [
                'direction' => $direction,
                'limit' => $limit,
                'hasMore' => $hasMore,
                'oldestSequence' => $rows->first()?->sequence,
                'newestSequence' => $rows->last()?->sequence,
            ],
        ]);
    }

    public function sendMessage(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->authorizeParticipant($user, $conversation);

        if ($this->isBlockedDirectConversation($conversation, $user)) {
            return $this->blockedResponse();
        }

        // A customer cannot write to a business that is closed for messages (3-02).
        $this->businessChats->assertCustomerCanSend($conversation, $user);

        $type = (string) $request->input('type', MessageType::TEXT);
        if (MessageType::isCommerce($type)) {
            // 3-11: order and reservation cards exist only in business chats, and
            // only the order API writes them (one card per order, tied to its row).
            return $conversation->isBusinessConversation()
                ? response()->json([
                    'code' => 'USE_ORDER_API',
                    'message' => 'Orders and reservations are placed from the business catalog.',
                ], 422)
                : response()->json([
                    'code' => 'BUSINESS_CHAT_ONLY',
                    'message' => 'Orders and reservations can only be placed in a chat with a business.',
                ], 422);
        }
        if (MessageType::isInteractive($type)) {
            return $this->storeGroupPost($request, $conversation);
        }

        if (MessageType::isAttachment($type)) {
            return $this->storeAttachmentMessage($request, $conversation, $type);
        }

        if ($type === MessageType::IMAGE || $request->hasFile('image')) {
            return $this->storeImageMessage($request, $conversation);
        }

        $validated = $request->validate([
            'type' => ['sometimes', 'string', Rule::in([MessageType::TEXT, MessageType::EMOJI])],
            'text' => ['required', 'string', 'max:4000'],
        ]);

        $type = $validated['type'] ?? 'text';
        $body = trim($validated['text']);

        if ($body === '') {
            return response()->json([
                'code' => 'EMPTY_MESSAGE',
                'message' => 'Message text is required.',
            ], 422);
        }

        $message = DB::transaction(function () use ($conversation, $user, $type, $body) {
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'sender_user_id' => $user->id,
                'type' => $type,
                'body' => $body,
            ]);

            $conversation->forceFill([
                'last_message_body' => $body,
                'last_message_at' => $message->created_at,
                'last_message_sender_user_id' => $user->id,
            ])->save();

            if (! $conversation->isBroadcast()) {
                ConversationParticipant::query()
                    ->where('conversation_id', $conversation->id)
                    ->where('user_id', '!=', $user->id)
                    // Blocked people (either direction) do not get unread bumps.
                    ->whereNotIn('user_id', UserBlock::hiddenUserIdsFor((int) $user->id))
                    ->increment('unread_count');
            }

            ConversationParticipant::query()
                ->where('conversation_id', $conversation->id)
                ->where('user_id', $user->id)
                ->update([
                    'last_read_at' => $message->created_at,
                    'unread_count' => 0,
                ]);

            $this->broadcasts->deliver($conversation, $message, $user);

            return $message;
        });

        return response()->json([
            'message' => $this->toMessagePayload($message, $user),
        ], 201);
    }

    public function deleteMessage(Request $request, Conversation $conversation, Message $message): JsonResponse
    {
        $user = $request->user();
        $this->authorizeParticipant($user, $conversation);

        $validated = $request->validate([
            'scope' => ['required', 'string', Rule::in(['me', 'everyone'])],
        ]);

        try {
            $this->messageDeletion->delete($conversation, $message, $user, $validated['scope']);
        } catch (AuthorizationException $e) {
            return response()->json([
                'code' => 'FORBIDDEN',
                'message' => $e->getMessage(),
            ], 403);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'code' => 'INVALID_REQUEST',
                'message' => $e->getMessage(),
            ], 422);
        }

        $this->realtime->messageDeleted($conversation, $message, $user, $validated['scope']);

        return response()->json(['ok' => true]);
    }

    public function setTyping(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->authorizeParticipant($user, $conversation);

        $validated = $request->validate([
            'typing' => ['required', 'boolean'],
        ]);

        $this->typing->setTyping($conversation, $user, (bool) $validated['typing']);
        $this->realtime->typing($conversation, $user, (bool) $validated['typing']);

        return response()->json(['ok' => true]);
    }

    public function typing(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->authorizeParticipant($user, $conversation);

        return response()->json([
            'typing' => $this->typing->typingUsers($conversation, $user),
        ]);
    }

    public function markRead(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->authorizeParticipant($user, $conversation);

        $now = now();
        // Read receipts off (1A-11): the reader's unread count clears, but senders
        // only ever see "delivered" from them.
        $sendsReceipts = $user->sendsReadReceipts();

        // Highest incoming message this call turns to "read" (receipts off: to
        // "delivered"); null when nothing changes.
        $readUpTo = app(MessageSequencer::class)->attempt(fn () => Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('sender_user_id', '!=', $user->id)
            ->whereNull($sendsReceipts ? 'read_at' : 'delivered_at')
            ->max('sequence'));
        // With receipts off no message turns "read", so the badge decides instead.
        $hadUnread = ! $sendsReceipts && ConversationParticipant::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $user->id)
            ->where('unread_count', '>', 0)
            ->exists();

        ConversationParticipant::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $user->id)
            ->update([
                'last_read_at' => $now,
                'unread_count' => 0,
            ]);

        if ($sendsReceipts) {
            Message::query()
                ->where('conversation_id', $conversation->id)
                ->where('sender_user_id', '!=', $user->id)
                ->whereNull('read_at')
                ->update(['read_at' => $now]);
        }

        Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('sender_user_id', '!=', $user->id)
            ->whereNull('delivered_at')
            ->update(['delivered_at' => $now]);

        if ($readUpTo !== null) {
            $this->realtime->receipts($sendsReceipts ? 'read' : 'delivered', $user, [(int) $conversation->id => (int) $readUpTo]);
        }
        if ($sendsReceipts ? $readUpTo !== null : $hadUnread) {
            // The reader's other devices clear their unread badge.
            $this->realtime->conversationChanged($conversation, 'read', [(int) $user->id]);
        }

        return response()->json(['ok' => true]);
    }

    public function actOnMessage(Request $request, Conversation $conversation, Message $message): JsonResponse
    {
        $user = $request->user();
        $this->authorizeParticipant($user, $conversation);

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['claim', 'unclaim', 'taken', 'release', 'vote', 'close', 'join', 'leave'])],
            'choice' => ['sometimes', 'nullable', 'string', 'max:40'],
            // 2-05: the vote's intended state (true = voted, false = not). Shipped apps omit it and toggle.
            'selected' => ['sometimes', 'nullable', 'boolean'],
        ]);

        $updated = $this->groupPosts->act($conversation, $message, $user, $validated);

        return response()->json([
            'message' => $this->toMessagePayload($updated, $user),
        ]);
    }

    private function storeImageMessage(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->authorizeParticipant($user, $conversation);

        $validated = $request->validate([
            'type' => ['sometimes', 'string', Rule::in([MessageType::IMAGE])],
            'text' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'image' => SniffedUpload::image(8192),
        ]);

        $message = $this->mediaMessages->createImage(
            $conversation,
            $user,
            $request->file('image'),
            isset($validated['text']) ? (string) $validated['text'] : null,
        );

        $this->broadcasts->deliver($conversation, $message, $user);

        return response()->json([
            'message' => $this->toMessagePayload($message, $user),
        ], 201);
    }

    /**
     * A voice note or a document, sent as multipart with the upload in `file`.
     * The type is decided from the file's content, never from what the client says.
     */
    private function storeAttachmentMessage(Request $request, Conversation $conversation, string $type): JsonResponse
    {
        $user = $request->user();
        $this->authorizeParticipant($user, $conversation);

        $isVoice = $type === MessageType::VOICE;
        $maxKb = (int) config($isVoice ? 'gocha.chat_media.voice_max_kb' : 'gocha.chat_media.file_max_kb');

        $validated = $request->validate([
            'type' => ['required', 'string', Rule::in(MessageType::attachments())],
            'file' => ['required', 'file', 'max:'.$maxKb],
            'text' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'durationSec' => [
                Rule::requiredIf($isVoice),
                'integer',
                'min:1',
                'max:'.(int) config('gocha.chat_media.voice_max_seconds'),
            ],
        ], [
            'file.max' => $isVoice
                ? 'This voice message is too long to send.'
                : 'This file is too large. The limit is '.(int) floor($maxKb / 1024).' MB.',
            'file.uploaded' => 'This file is too large to upload.',
        ]);

        $upload = $request->file('file');
        $detected = $isVoice
            ? $this->uploadInspector->inspectVoice($upload)
            : $this->uploadInspector->inspectFile($upload);

        if ($detected === null) {
            return response()->json([
                'code' => 'UNSUPPORTED_FILE_TYPE',
                'message' => $isVoice
                    ? 'This recording is not a supported audio format.'
                    : 'This type of file cannot be sent.',
                'retryable' => false,
            ], 422);
        }

        $message = $isVoice
            ? $this->mediaMessages->createVoice($conversation, $user, $upload, $detected, (int) $validated['durationSec'])
            : $this->mediaMessages->createFile(
                $conversation,
                $user,
                $upload,
                $detected,
                isset($validated['text']) ? (string) $validated['text'] : null,
            );

        $this->broadcasts->deliver($conversation, $message, $user);

        if ($isVoice) {
            // Queued after commit; OpenAI is never called inside this request (2-08).
            $this->voiceTranscripts->queue($conversation, $message, $user);
            $message->unsetRelation('transcript');
        }

        return response()->json([
            'message' => $this->toMessagePayload($message, $user),
        ], 201);
    }

    private function storeGroupPost(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->authorizeParticipant($user, $conversation);

        $validated = $request->validate([
            'type' => ['required', 'string', Rule::in(MessageType::interactive())],
            'title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'location' => ['sometimes', 'nullable', 'string', 'max:120'],
            'locationKind' => ['sometimes', 'nullable', 'string', Rule::in(GroupPostService::LOCATION_KINDS)],
            'question' => ['sometimes', 'nullable', 'string', 'max:200'],
            'kind' => ['sometimes', 'nullable', 'string', Rule::in(['vote', 'multi'])],
            'anonymous' => ['sometimes', 'boolean'],
            'options' => ['sometimes', 'array', 'max:12'],
            'options.*' => ['nullable'],
            'when' => ['sometimes', 'nullable', 'string', 'max:80'],
            'where' => ['sometimes', 'nullable', 'string', 'max:120'],
            // Ride (2-06). Required for a ride in GroupPostService::rideMetadata.
            'origin' => ['sometimes', 'nullable', 'string', 'max:120'],
            'destination' => ['sometimes', 'nullable', 'string', 'max:120'],
            'date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:yesterday'],
            'time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'seats' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.GroupPostService::RIDE_MAX_SEATS],
            'image' => SniffedUpload::image(8192, SniffedUpload::PHOTO_OR_GIF, 'sometimes'),
        ]);

        $message = $this->groupPosts->create(
            $conversation,
            $user,
            $validated,
            $request->file('image'),
        );

        return response()->json([
            'message' => $this->toMessagePayload($message, $user),
        ], 201);
    }

    public function addParticipant(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->authorizeBroadcastOwner($user, $conversation);

        $validated = $request->validate([
            'userId' => ['required', 'integer', 'exists:users,id'],
        ]);

        $memberId = (int) $validated['userId'];
        if ($memberId === (int) $user->id) {
            return response()->json([
                'code' => 'INVALID_PARTICIPANT',
                'message' => 'You are already on this broadcast.',
            ], 422);
        }

        if (UserBlock::existsBetween((int) $user->id, $memberId)) {
            return $this->blockedResponse();
        }

        $exists = ConversationParticipant::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $memberId)
            ->exists();
        if ($exists) {
            $conversation->load(['participants', 'participantRows']);

            return response()->json([
                'conversation' => $this->toConversationPayload($conversation, $user),
            ]);
        }

        ConversationParticipant::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $memberId,
        ]);

        $conversation->load(['participants', 'participantRows']);
        $this->realtime->conversationChanged($conversation, 'participants');

        return response()->json([
            'conversation' => $this->toConversationPayload($conversation, $user),
        ]);
    }

    public function removeParticipant(Request $request, Conversation $conversation, User $user): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeBroadcastOwner($actor, $conversation);

        $memberId = (int) $user->id;
        if ($memberId === (int) $actor->id || $memberId === (int) $conversation->created_by_user_id) {
            return response()->json([
                'code' => 'INVALID_PARTICIPANT',
                'message' => 'You cannot remove the broadcast owner.',
            ], 422);
        }

        DB::transaction(function () use ($conversation, $memberId) {
            ConversationParticipant::query()
                ->where('conversation_id', $conversation->id)
                ->where('user_id', $memberId)
                ->delete();
            ConversationParticipant::forgetSuggestedReplies((int) $conversation->id, [$memberId]);
        });

        $conversation->load(['participants', 'participantRows']);
        $this->realtime->conversationChanged($conversation, 'participants');
        // Only broadcast lists reach this point, and a recipient must never learn that a
        // list exists, so the removed person is told nothing. When group removal is
        // built, tell the removed member with
        // conversationChanged($conversation, 'removed', [$memberId]).

        return response()->json([
            'conversation' => $this->toConversationPayload($conversation, $actor),
        ]);
    }

    private function storeNamedConversation(Request $request, string $type): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', Rule::in([ConversationType::GROUP, ConversationType::BROADCAST])],
            'name' => ['required', 'string', 'max:120'],
            'participantUserIds' => ['sometimes', 'array', 'max:255'],
            'participantUserIds.*' => ['integer', 'exists:users,id', 'distinct'],
        ]);

        $user = $request->user();
        $name = trim($validated['name']);
        if ($name === '') {
            return response()->json([
                'code' => $type === ConversationType::BROADCAST ? 'INVALID_BROADCAST_NAME' : 'INVALID_GROUP_NAME',
                'message' => $type === ConversationType::BROADCAST
                    ? 'Broadcast name is required.'
                    : 'Group name is required.',
            ], 422);
        }

        // People blocked in either direction are left out of new groups and broadcasts.
        $hidden = UserBlock::hiddenUserIdsFor((int) $user->id);
        $memberIds = collect($validated['participantUserIds'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->reject(fn (int $id) => $id === (int) $user->id || in_array($id, $hidden, true))
            ->unique()
            ->values();

        $conversation = DB::transaction(function () use ($user, $name, $memberIds, $type) {
            $conversation = Conversation::query()->create([
                'type' => $type,
                'name' => $name,
                'created_by_user_id' => $user->id,
            ]);

            ConversationParticipant::query()->create([
                'conversation_id' => $conversation->id,
                'user_id' => $user->id,
            ]);

            foreach ($memberIds as $memberId) {
                ConversationParticipant::query()->create([
                    'conversation_id' => $conversation->id,
                    'user_id' => $memberId,
                ]);
            }

            return $conversation;
        });

        $conversation->load(['participants', 'participantRows']);
        $this->realtime->conversationChanged($conversation, 'created');

        return response()->json([
            'conversation' => $this->toConversationPayload($conversation, $user),
        ], 201);
    }

    private function authorizeBroadcastOwner(User $user, Conversation $conversation): void
    {
        $this->authorizeParticipant($user, $conversation);
        if (! $conversation->isBroadcast()) {
            abort(422, 'Members can only be edited on a broadcast.');
        }
        $ownerId = (int) ($conversation->created_by_user_id ?? 0);
        if ($ownerId !== 0 && $ownerId !== (int) $user->id) {
            abort(403, 'Only the broadcast owner can add or remove members.');
        }
    }

    private function visibleMessagesQuery(Conversation $conversation, User $viewer)
    {
        return $conversation->messages()
            ->whereNull('deleted_at')
            ->whereDoesntHave('hides', fn ($query) => $query->where('user_id', $viewer->id));
    }

    private function authorizeParticipant(User $user, Conversation $conversation): void
    {
        if ($conversation->isBroadcast() && ! $conversation->isBroadcastOwner($user)) {
            abort(403, 'Broadcasts can only be sent by the owner. Replies go to the private chat.');
        }

        // The realtime channels use the same rule (routes/channels.php).
        if (! $conversation->allowsParticipant($user)) {
            abort(403, 'You are not a participant in this conversation.');
        }
    }

    private function findDirectConversation(int $userId, int $otherUserId): ?Conversation
    {
        return Conversation::query()
            ->where('type', ConversationType::DM)
            ->personal()
            ->whereHas('participantRows', fn ($query) => $query->where('user_id', $userId))
            ->whereHas('participantRows', fn ($query) => $query->where('user_id', $otherUserId))
            ->first();
    }

    /**
     * @return array<int, array{hasStatus: bool, unseen: bool}>
     */
    private function statusFlagsFor(User $viewer, Conversation $conversation): array
    {
        if (! $conversation->isDirectMessage()) {
            return [];
        }

        $otherId = $conversation->otherParticipant($viewer)?->id;

        return $this->statuses->summariesForUsers($viewer, $otherId ? [$otherId] : []);
    }

    /**
     * @param  array<int, array{hasStatus: bool, unseen: bool}>  $statusFlags
     */
    /** @var array<int, array<int, int>> */
    private array $blockedUserIds = [];

    /**
     * Users the viewer has blocked, cached for the request.
     *
     * @return array<int, int>
     */
    private function blockedUserIdsFor(User $viewer): array
    {
        return $this->blockedUserIds[$viewer->id] ??= UserBlock::query()
            ->where('blocker_user_id', $viewer->id)
            ->pluck('blocked_user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @var array<int, Message|null> Latest visible incoming message per conversation id, for list previews. */
    private array $latestIncoming = [];

    /**
     * Load the preview message for every listed chat in two queries instead of
     * one per chat. Same rule as the single-chat lookup in toConversationPayload.
     *
     * @param  \Illuminate\Support\Collection<int, Conversation>  $conversations
     */
    private function preloadLatestIncoming($conversations, User $viewer): void
    {
        $this->latestIncoming = [];
        $ids = $conversations
            ->filter(fn (Conversation $conversation) => $conversation->last_message_body !== null
                && (int) $conversation->last_message_sender_user_id !== (int) $viewer->id)
            ->pluck('id')
            ->all();
        if ($ids === []) {
            return;
        }

        $blocked = $this->blockedUserIdsFor($viewer);
        $latestIds = Message::query()
            ->selectRaw('MAX(id) as latest_id')
            ->whereIn('conversation_id', $ids)
            ->where('sender_user_id', '!=', $viewer->id)
            ->when($blocked !== [], fn ($query) => $query->whereNotIn('sender_user_id', $blocked))
            ->whereNull('deleted_at')
            ->groupBy('conversation_id')
            ->pluck('latest_id');

        $messages = $latestIds->isEmpty()
            ? collect()
            // The sender: a stored translation is shown only while they allow AI (4-02).
            : Message::query()->with('sender')->whereIn('id', $latestIds)->get()->keyBy('conversation_id');

        foreach ($ids as $id) {
            $this->latestIncoming[(int) $id] = $messages->get($id);
        }
    }

    private function isBlockedDirectConversation(Conversation $conversation, User $user): bool
    {
        if (! $conversation->isDirectMessage()) {
            return false;
        }

        $other = $conversation->otherParticipant($user);

        return $other !== null && UserBlock::existsBetween($user->id, $other->id);
    }

    private function blockedResponse(): JsonResponse
    {
        return response()->json([
            'code' => 'USER_BLOCKED',
            'message' => 'You can\'t message this person.',
        ], 403);
    }

    private function toConversationPayload(Conversation $conversation, User $viewer, array $statusFlags = []): array
    {
        $isGroup = $conversation->isGroup();
        $isBroadcast = $conversation->isBroadcast();
        $other = ($isGroup || $isBroadcast) ? null : $conversation->otherParticipant($viewer);
        $participantRow = $conversation->participantRows
            ->firstWhere('user_id', $viewer->id);

        $displayName = $conversation->displayNameFor($viewer);
        $preview = $conversation->last_message_body ?? 'No messages yet';
        if ($preview !== 'No messages yet' && $conversation->last_message_sender_user_id !== $viewer->id) {
            // Never preview text from someone the viewer has blocked, or a
            // message its sender deleted for everyone.
            $blocked = $this->blockedUserIdsFor($viewer);
            $lastIncoming = array_key_exists((int) $conversation->id, $this->latestIncoming)
                ? $this->latestIncoming[(int) $conversation->id]
                : ($conversation->relationLoaded('messages')
                ? $conversation->messages
                    ->where('sender_user_id', '!=', $viewer->id)
                    ->whereNotIn('sender_user_id', $blocked)
                    ->whereNull('deleted_at')
                    ->sortByDesc('id')
                    ->first()
                : $conversation->messages()
                    ->where('sender_user_id', '!=', $viewer->id)
                    ->when($blocked !== [], fn ($query) => $query->whereNotIn('sender_user_id', $blocked))
                    ->whereNull('deleted_at')
                    ->orderByDesc('id')
                    ->first());
            if ($lastIncoming) {
                $preview = $this->translations->decorateCached($lastIncoming, $viewer)['text'];
                if (MessageType::isInteractive((string) $lastIncoming->type) || MessageType::isCommerce((string) $lastIncoming->type)) {
                    // A group post reads "Ride: Woodmere → JFK", as the poster's own row does.
                    $preview = MessagePreview::post((string) $lastIncoming->type, (string) $preview);
                } elseif (trim((string) $preview) === '') {
                    // A photo, voice note or file sent without a caption.
                    $preview = MessagePreview::for($lastIncoming);
                }
            } elseif (in_array((int) $conversation->last_message_sender_user_id, $blocked, true)) {
                $preview = 'No messages yet';
            }
        }
        if (
            $preview !== 'No messages yet' &&
            $conversation->last_message_sender_user_id === $viewer->id
        ) {
            $preview = 'You: '.$preview;
        }
        $lastActivityAt = ($conversation->last_message_at ?? $conversation->updated_at)?->toIso8601String();
        $business = $this->businessContext($conversation, $viewer);

        return [
            'id' => $conversation->id,
            'type' => $conversation->type,
            'name' => $displayName,
            'avatarUrl' => $business['role'] === 'customer'
                ? ($conversation->businessListing?->logoPhotoUrl() ?? $other?->avatarUrl())
                : $other?->avatarUrl(),
            'avatarLabel' => $this->avatarLabel($displayName),
            'avatarColor' => $this->avatarColor($other?->id ?? $conversation->id),
            'otherUserId' => $other?->id,
            // Only direct chats have a server-side block state; groups keep the app's own flag.
            'isBlocked' => $other === null ? null : in_array($other->id, $this->blockedUserIdsFor($viewer), true),
            'preview' => $preview,
            'lastActivityAt' => $lastActivityAt,
            'unreadCount' => (int) ($participantRow?->unread_count ?? 0),
            // The viewer's own flags (1A-09). Shipped builds ignore these keys.
            ...($participantRow?->chatFlags() ?? ConversationParticipant::defaultChatFlags()),
            // The other side is a business: a business thread for its customer, or a person in business mode.
            'isBusiness' => $business['role'] === 'customer' || ($business['role'] === null && ($other?->isBusinessProfileMode() ?? false)),
            // Business conversations (3-02). Null on personal chats.
            'businessRole' => $business['role'],
            'business' => $business['listing'],
            'isGroup' => $isGroup,
            'isBroadcast' => $isBroadcast,
            'createdByUserId' => $conversation->created_by_user_id ? (int) $conversation->created_by_user_id : null,
            'groupCount' => $isBroadcast
                ? max(0, $conversation->participants->count() - 1)
                : ($isGroup ? $conversation->participants->count() : null),
            'members' => ($isGroup || $isBroadcast)
                ? $conversation->participants->map(fn (User $member) => [
                    'id' => $member->id,
                    'displayName' => $member->chatDisplayName(),
                    'username' => $member->username,
                ])->values()->all()
                : [],
            'hasStatus' => (bool) ($statusFlags[$other?->id ?? 0]['hasStatus'] ?? false),
            'statusUnseen' => (bool) ($statusFlags[$other?->id ?? 0]['unseen'] ?? false),
        ];
    }

    /**
     * The viewer's side of a business conversation and the listing it is about.
     *
     * @return array{role: 'customer'|'owner'|null, listing: array<string, mixed>|null}
     */
    private function businessContext(Conversation $conversation, User $viewer): array
    {
        if (! $conversation->isBusinessConversation()) {
            return ['role' => null, 'listing' => null];
        }

        $listing = $conversation->businessListing;

        return [
            'role' => $conversation->isBusinessCustomer($viewer) ? 'customer' : 'owner',
            'listing' => [
                'id' => $listing?->id,
                'slug' => $listing?->slug,
                'name' => $listing?->name ?? $conversation->name,
                'logoPhotoUrl' => $listing?->logoPhotoUrl(),
                // The customer may write only while this is true; the owner can always answer.
                'acceptingMessages' => $listing !== null && $listing->isApproved() && (bool) $listing->chat_enabled,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function toMessagePayload(Message $message, User $viewer, ?TranslationBudget $budget = null): array
    {
        return $this->messagePayloads->make($message, $viewer, $budget);
    }

    private function markIncomingMessagesDelivered(User $user, ?Conversation $conversation = null): void
    {
        $query = Message::query()
            ->where('sender_user_id', '!=', $user->id)
            ->whereNull('delivered_at');

        if ($conversation) {
            $query->where('conversation_id', $conversation->id);
        } else {
            $conversationIds = ConversationParticipant::query()
                ->where('user_id', $user->id)
                ->pluck('conversation_id');

            if ($conversationIds->isEmpty()) {
                return;
            }

            $query->whereIn('conversation_id', $conversationIds);
        }

        // Which conversations change, and up to which message, so senders can be told.
        $pending = app(MessageSequencer::class)->attempt(fn () => (clone $query)
            ->selectRaw('conversation_id, MAX(sequence) as up_to_sequence')
            ->groupBy('conversation_id')
            ->pluck('up_to_sequence', 'conversation_id'));

        if ($pending === null) {
            // Sequence columns are not there yet (mid-deploy): behave as before them.
            $query->update(['delivered_at' => now()]);

            return;
        }

        if ($pending->isEmpty()) {
            return;
        }

        $query->update(['delivered_at' => now()]);

        $this->realtime->receipts(
            'delivered',
            $user,
            $pending
                ->filter(fn ($upToSequence) => $upToSequence !== null)
                ->map(fn ($upToSequence) => (int) $upToSequence)
                ->all(),
        );
    }

    /**
     * Opaque cursor for the paginated conversation list: the sort key of the last row.
     */
    private function encodeConversationCursor(Conversation $conversation): string
    {
        $json = json_encode([
            'm' => $conversation->last_message_at?->format('Y-m-d H:i:s'),
            'u' => $conversation->updated_at?->format('Y-m-d H:i:s'),
            'id' => (int) $conversation->id,
        ]);

        return rtrim(strtr(base64_encode((string) $json), '+/', '-_'), '=');
    }

    /**
     * @return array{lastMessageAt: string|null, updatedAt: string, id: int}|null
     */
    private function decodeConversationCursor(string $cursor): ?array
    {
        $decoded = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);
        if (! is_array($decoded) || ! is_int($decoded['id'] ?? null) || ! array_key_exists('m', $decoded)) {
            return null;
        }

        $isTimestamp = function (mixed $value): bool {
            if (! is_string($value)) {
                return false;
            }

            try {
                return Carbon::createFromFormat('Y-m-d H:i:s', $value)?->format('Y-m-d H:i:s') === $value;
            } catch (\Throwable) {
                return false;
            }
        };

        if (! $isTimestamp($decoded['u'] ?? null) || ($decoded['m'] !== null && ! $isTimestamp($decoded['m']))) {
            return null;
        }

        return ['lastMessageAt' => $decoded['m'], 'updatedAt' => $decoded['u'], 'id' => $decoded['id']];
    }

    private function avatarLabel(string $name): string
    {
        return MessagePayloadFactory::avatarLabel($name);
    }

    private function avatarColor(int $seed): string
    {
        $colors = ['#1B00D8', '#00669c', '#00734a', '#5b42f3', '#c45c26', '#3d9a8b', '#5b8def', '#e07a5f'];

        return $colors[abs($seed) % count($colors)];
    }
}
