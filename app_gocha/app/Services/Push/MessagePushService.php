<?php

namespace App\Services\Push;

use App\Jobs\Push\SendCommercePushes;
use App\Jobs\Push\SendMessagePushes;
use App\Jobs\Push\SendTrailingConversationPush;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\DevicePushToken;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use App\Support\MessagePreview;
use App\Support\MessageType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Push notifications for new chat messages (docs/design/push.md): who gets
 * one, what it may say, and how often. Queued from ChatRealtime after commit
 * and run by the jobs in App\Jobs\Push; nothing here runs inside a request.
 */
class MessagePushService
{
    public const GENERIC_TITLE = 'Gocha';

    public const GENERIC_BODY = 'New message';

    private const PREVIEW_LENGTH = 160;

    /** Accounts per job when a message has a large audience. */
    public const FAN_OUT_SIZE = 100;

    public function __construct(private readonly PushTokenRegistry $tokens) {}

    public function enabled(): bool
    {
        return (bool) config('gocha.push.enabled');
    }

    /**
     * Queue the pushes for messages that were just committed. Only ids go on
     * the queue. A failure is reported and never reaches the request.
     *
     * @param  list<Message>  $messages
     */
    public function messagesCreated(array $messages): void
    {
        // A call-log entry is not a new message to announce: ringing and missed-call
        // notifications belong to the call push (CallPushService, 1B-03/1B-04).
        $messages = array_values(array_filter(
            $messages,
            fn (Message $message) => (string) $message->type !== MessageType::CALL,
        ));

        if (! $this->enabled() || $messages === []) {
            return;
        }

        try {
            if ($this->queueRunsInRequest()) {
                // Same gate as realtime: pushing would call FCM inside the request.
                if (Cache::add('gocha.push.sync_queue_warned', 1, 3600)) {
                    Log::warning('gocha.push.skipped_sync_queue');
                }

                return;
            }

            SendMessagePushes::dispatch(array_values(array_map(fn (Message $message) => (int) $message->id, $messages)));
        } catch (Throwable $e) {
            if (app()->runningUnitTests()) {
                throw $e;
            }

            report($e);
        }
    }

    /**
     * Queue the push for a status change of an order or reservation card
     * (3-11), after the surrounding transaction commits. `$body` is a status
     * line ("Order: Preparing", CommerceText::statusLine), never item names,
     * addresses or notes; only ids and that line go on the queue.
     *
     * @param  list<int>  $userIds  the other party (CommerceCards::recipients)
     * @param  int|null  $actorId  who made the change; null for the system
     */
    public function commerceUpdated(int $messageId, array $userIds, ?int $actorId, string $body): void
    {
        if (! $this->enabled() || $userIds === []) {
            return;
        }

        DB::afterCommit(function () use ($messageId, $userIds, $actorId, $body) {
            try {
                if ($this->queueRunsInRequest()) {
                    if (Cache::add('gocha.push.sync_queue_warned', 1, 3600)) {
                        Log::warning('gocha.push.skipped_sync_queue');
                    }

                    return;
                }

                SendCommercePushes::dispatch($messageId, array_values(array_map('intval', $userIds)), $actorId, $body);
            } catch (Throwable $e) {
                if (app()->runningUnitTests()) {
                    throw $e;
                }

                report($e);
            }
        });
    }

    /**
     * Send the status-change push of a card (SendCommercePushes). The same
     * rules as a new message, except that the person who made the change is
     * the one left out (the card's sender is the customer, who must hear about
     * the owner's moves), and a status change is never held back by the
     * per-chat window.
     *
     * @param  list<int>  $userIds
     */
    public function deliverCommerce(int $messageId, array $userIds, ?int $actorId, string $body): void
    {
        if (! $this->enabled() || $userIds === []) {
            return;
        }

        $audience = $this->audience([$messageId], $userIds, $actorId ?? 0);
        $due = $this->rateLimit($audience, true);
        if ($due === []) {
            return;
        }

        $badges = $this->badgesByToken($due);
        $pushes = [];
        foreach ($due as $entry) {
            foreach ($entry['tokens'] as $token) {
                $pushes[] = $this->pushFor($entry, $token, $badges[$token->token_hash] ?? 0, $body);
            }
        }

        $results = app(PushSender::class)->sendMany($pushes);
        $dead = [];
        foreach ($results as $key => $result) {
            if ($result->isDeadToken()) {
                $dead[] = $pushes[$key]->token;
            }
        }
        if ($dead !== []) {
            Log::info('gocha.push.tokens_pruned', ['rows' => $this->tokens->pruneTokens($dead)]);
        }
    }

    /**
     * Send the pushes for these messages.
     *
     * @param  list<int>  $messageIds
     * @param  list<int>|null  $onlyUserIds  limit the audience to these accounts (fan-out part, trailing push)
     * @param  bool  $force  skip the per-chat rate limit (trailing push)
     */
    public function deliver(array $messageIds, ?array $onlyUserIds = null, bool $force = false): void
    {
        if (! $this->enabled() || $messageIds === []) {
            return;
        }

        // A large audience is split into one job per FAN_OUT_SIZE accounts, so no job
        // outlives its timeout and a retry repeats one part at most.
        if ($onlyUserIds === null) {
            $memberIds = $this->memberIds($messageIds);
            if (count($memberIds) > self::FAN_OUT_SIZE) {
                foreach (array_chunk($memberIds, self::FAN_OUT_SIZE) as $part) {
                    SendMessagePushes::dispatch($messageIds, $part);
                }

                return;
            }
        }

        $due = $this->rateLimit($this->audience($messageIds, $onlyUserIds), $force);
        if ($due === []) {
            return;
        }

        $badges = $this->badgesByToken($due);
        $pushes = [];
        foreach ($due as $entry) {
            foreach ($entry['tokens'] as $token) {
                $pushes[] = $this->pushFor($entry, $token, $badges[$token->token_hash] ?? 0);
            }
        }

        $results = app(PushSender::class)->sendMany($pushes);

        $dead = [];
        foreach ($results as $key => $result) {
            if ($result->isDeadToken()) {
                $dead[] = $pushes[$key]->token;
            }
        }
        if ($dead !== []) {
            Log::info('gocha.push.tokens_pruned', ['rows' => $this->tokens->pruneTokens($dead)]);
        }
    }

    /**
     * The trailing push of the rate limit: tell the account about the newest
     * message that arrived in the chat while it was held back.
     */
    public function deliverLatest(int $userId, int $conversationId, int $fromMessageId): void
    {
        if ($this->enabled()) {
            // Read in the meantime: nothing left to announce.
            $unread = (int) ConversationParticipant::query()
                ->where('conversation_id', $conversationId)
                ->where('user_id', $userId)
                ->value('unread_count');

            // Skip senders hidden from this account, or a blocked member's message
            // would stand in front of a held one that should be announced.
            $latestId = $unread === 0 ? null : Message::query()
                ->where('conversation_id', $conversationId)
                ->where('id', '>=', $fromMessageId)
                ->where('sender_user_id', '!=', $userId)
                ->whereNotIn('sender_user_id', UserBlock::hiddenUserIdsFor($userId))
                ->whereNull('deleted_at')
                ->max('id');

            if ($latestId !== null) {
                $this->deliver([(int) $latestId], [$userId], true);
            }
        }

        // Only now may the next trailing push be queued: if the send above threw,
        // the job retries and the key keeps a second trailing job from piling up.
        Cache::forget($this->pendingKey($userId, $conversationId));
    }

    /**
     * Everyone who could be told about these messages, before any rule: the
     * members of their chats. Used to size the fan-out.
     *
     * @param  list<int>  $messageIds
     * @return list<int>
     */
    private function memberIds(array $messageIds): array
    {
        return ConversationParticipant::query()
            ->whereIn('conversation_id', Message::query()->whereIn('id', $messageIds)->select('conversation_id'))
            ->distinct()
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Who is told about which message. One entry per (account, chat): when a
     * batch holds several messages of one chat, only the newest is announced.
     *
     * Not told: the sender, anyone blocked in either direction, members who
     * muted the chat, accounts with message notifications off, accounts with
     * no device. A broadcast list itself notifies nobody; its recipients are
     * told through the private-chat copies, like any other DM.
     *
     * @param  list<int>  $messageIds
     * @param  int|null  $actorId  a card's status change (3-11): leave out this
     *                             person (0 = the system, nobody) instead of the
     *                             sender, and apply their blocks
     * @return list<array{user: User, row: ConversationParticipant, conversation: Conversation, message: Message, tokens: list<DevicePushToken>}>
     */
    private function audience(array $messageIds, ?array $onlyUserIds, ?int $actorId = null): array
    {
        $messages = Message::query()
            ->with('sender.activeBusinessListing')
            ->whereIn('id', $messageIds)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get();

        $conversations = Conversation::query()
            ->with('participantRows')
            ->whereIn('id', $messages->pluck('conversation_id')->unique()->all())
            ->get()
            ->keyBy('id');

        $picked = [];
        $hiddenBySender = [];
        foreach ($messages as $message) {
            $conversation = $conversations->get((int) $message->conversation_id);
            if (! $conversation || $conversation->isBroadcast()) {
                continue;
            }

            $senderId = $actorId ?? (int) $message->sender_user_id;
            $hiddenBySender[$senderId] ??= $senderId > 0 ? UserBlock::hiddenUserIdsFor($senderId) : [];

            foreach ($conversation->participantRows as $row) {
                $userId = (int) $row->user_id;
                if ($userId === $senderId
                    || ($onlyUserIds !== null && ! in_array($userId, $onlyUserIds, true))
                    || in_array($userId, $hiddenBySender[$senderId], true)
                    || $row->isMuted()) {
                    continue;
                }

                // Ordered by id, so a later message of the same chat replaces an earlier one.
                $picked[$userId.':'.$conversation->id] = [
                    'row' => $row,
                    'conversation' => $conversation,
                    'message' => $message,
                ];
            }
        }

        if ($picked === []) {
            return [];
        }

        $userIds = array_values(array_unique(array_map(fn (array $entry) => (int) $entry['row']->user_id, $picked)));
        $users = User::query()->whereIn('id', $userIds)->get()->keyBy('id');
        $tokens = $this->liveTokens()->whereIn('user_id', $userIds)->orderBy('id')->get()->groupBy('user_id');

        $audience = [];
        foreach ($picked as $entry) {
            $user = $users->get((int) $entry['row']->user_id);
            // One push per physical token, even if the account has it under two device ids.
            $userTokens = $user ? ($tokens->get($user->id)?->unique('token_hash')->values()->all() ?? []) : [];
            if (! $user || $userTokens === [] || ! $user->notificationPreferences()['messages']) {
                continue;
            }

            $audience[] = $entry + ['user' => $user, 'tokens' => $userTokens];
        }

        return $audience;
    }

    /**
     * One chat is pushed to one account at most once per collapse window. The
     * first message goes out at once; while the window is open later ones are
     * held, and one trailing job announces the newest when the window closes.
     *
     * @param  list<array<string, mixed>>  $audience
     * @return list<array<string, mixed>>
     */
    private function rateLimit(array $audience, bool $force): array
    {
        $seconds = (int) config('gocha.push.collapse_seconds', 5);
        if ($seconds <= 0) {
            return $audience;
        }

        $due = [];
        foreach ($audience as $entry) {
            $userId = (int) $entry['user']->id;
            $conversationId = (int) $entry['conversation']->id;
            $windowKey = "gocha.push.window.{$userId}.{$conversationId}";

            if ($force) {
                Cache::put($windowKey, 1, $seconds);
            } elseif (! Cache::add($windowKey, 1, $seconds)) {
                if (Cache::add($this->pendingKey($userId, $conversationId), 1, $seconds + 60)) {
                    SendTrailingConversationPush::dispatch($userId, $conversationId, (int) $entry['message']->id)
                        ->delay($seconds);
                }

                continue;
            }

            $due[] = $entry;
        }

        return $due;
    }

    /**
     * Rows that may be pushed to. A row registered with a Sanctum token is only
     * good while that token is: when it is gone or expired the account is signed
     * out on that device. Rows of web cookie sessions carry no token.
     */
    private function liveTokens(): Builder
    {
        return DevicePushToken::query()->where(function (Builder $query) {
            $query->whereNull('personal_access_token_id')
                ->orWhereExists(function ($sub) {
                    $sub->selectRaw('1')
                        ->from('personal_access_tokens')
                        ->whereColumn('personal_access_tokens.id', 'device_push_tokens.personal_access_token_id')
                        ->where(function ($alive) {
                            $alive->whereNull('personal_access_tokens.expires_at')
                                ->orWhere('personal_access_tokens.expires_at', '>', now());
                        });
                });
        });
    }

    /**
     * The app icon badge is one number per install, so it counts the unread
     * messages of every account registered with the same push token. The
     * token, not the device id, says what one install is: the device id is
     * chosen by the client and two installs could claim the same one.
     *
     * @param  list<array<string, mixed>>  $due
     * @return array<string, int> token hash => unread messages
     */
    private function badgesByToken(array $due): array
    {
        $hashes = [];
        foreach ($due as $entry) {
            foreach ($entry['tokens'] as $token) {
                $hashes[$token->token_hash] = true;
            }
        }

        $accounts = $this->liveTokens()
            ->whereIn('token_hash', array_map('strval', array_keys($hashes)))
            ->get(['token_hash', 'user_id'])
            ->unique(fn (DevicePushToken $row) => $row->token_hash.':'.$row->user_id);

        $unread = ConversationParticipant::query()
            ->whereIn('user_id', $accounts->pluck('user_id')->unique()->all())
            ->where('unread_count', '>', 0)
            ->groupBy('user_id')
            ->selectRaw('user_id, SUM(unread_count) as unread')
            ->pluck('unread', 'user_id');

        $badges = [];
        foreach ($accounts as $account) {
            $badges[$account->token_hash] = ($badges[$account->token_hash] ?? 0) + (int) ($unread[$account->user_id] ?? 0);
        }

        return $badges;
    }

    /**
     * What the notification says. A hidden or locked chat, or previews turned
     * off, gets no sender, no chat name and no text, in the visible part and
     * in the data alike. Sound off makes it silent.
     *
     * @param  array<string, mixed>  $entry
     */
    private function pushFor(array $entry, DevicePushToken $token, int $badge, ?string $bodyOverride = null): PushMessage
    {
        /** @var User $user */
        $user = $entry['user'];
        /** @var Conversation $conversation */
        $conversation = $entry['conversation'];
        /** @var Message $message */
        $message = $entry['message'];
        $preferences = $user->notificationPreferences();

        $contentHidden = $entry['row']->hidesMessageContent() || ! $preferences['previews'];
        $title = self::GENERIC_TITLE;
        $body = self::GENERIC_BODY;

        if (! $contentHidden) {
            $senderName = trim((string) $message->sender?->chatDisplayName());
            $preview = $bodyOverride ?? $this->preview($message);

            if ($conversation->isGroup()) {
                $title = trim((string) $conversation->name) ?: 'Group';
                $body = $senderName !== '' ? $senderName.': '.$preview : $preview;
            } elseif ($conversation->isBusinessConversation()) {
                // 3-02: the customer sees the business name, the owner the customer's name.
                $title = trim($conversation->displayNameFor($user)) ?: self::GENERIC_TITLE;
                $body = $preview;
            } else {
                $title = $senderName !== '' ? $senderName : self::GENERIC_TITLE;
                $body = $preview;
            }
        }

        return new PushMessage(
            token: (string) $token->token,
            platform: (string) $token->platform,
            accountId: (int) $user->id,
            conversationId: (int) $conversation->id,
            messageId: (int) $message->id,
            sequence: $message->sequence,
            title: $title,
            body: $body,
            contentHidden: $contentHidden,
            silent: ! $preferences['sound'],
            badge: $badge,
            collapseKey: 'a'.$user->id.'c'.$conversation->id,
        );
    }

    private function preview(Message $message): string
    {
        $type = (string) $message->type;
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $message->body));

        if (MessageType::isInteractive($type) || MessageType::isCommerce($type)) {
            // The same words as the chat list (MessagePreview::post): type and title only.
            return Str::limit(MessagePreview::post($type, $text), self::PREVIEW_LENGTH);
        }

        return Str::limit(
            $text !== '' ? $text : MessagePreview::placeholder($type, $message->metadata),
            self::PREVIEW_LENGTH,
        );
    }

    private function pendingKey(int $userId, int $conversationId): string
    {
        return "gocha.push.pending.{$userId}.{$conversationId}";
    }

    /** True when a queued job would run inside the web request (sync queue outside local and tests). */
    private function queueRunsInRequest(): bool
    {
        $driver = config('queue.connections.'.config('queue.default').'.driver');

        return $driver === 'sync' && ! app()->environment('local', 'testing');
    }
}
