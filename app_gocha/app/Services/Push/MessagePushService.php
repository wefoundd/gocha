<?php

namespace App\Services\Push;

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
use Illuminate\Support\Facades\Cache;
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
     * Send the pushes for these messages.
     *
     * @param  list<int>  $messageIds
     * @param  int|null  $onlyUserId  limit the audience to one account (trailing push)
     * @param  bool  $force  skip the per-chat rate limit (trailing push)
     */
    public function deliver(array $messageIds, ?int $onlyUserId = null, bool $force = false): void
    {
        if (! $this->enabled() || $messageIds === []) {
            return;
        }

        $due = $this->rateLimit($this->audience($messageIds, $onlyUserId), $force);
        if ($due === []) {
            return;
        }

        $badges = $this->badgesByDevice($due);
        $pushes = [];
        foreach ($due as $entry) {
            foreach ($entry['tokens'] as $token) {
                $pushes[] = $this->pushFor($entry, $token, $badges[$token->device_id] ?? 0);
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
        Cache::forget($this->pendingKey($userId, $conversationId));
        if (! $this->enabled()) {
            return;
        }

        // Read in the meantime: nothing left to announce.
        $unread = (int) ConversationParticipant::query()
            ->where('conversation_id', $conversationId)
            ->where('user_id', $userId)
            ->value('unread_count');
        if ($unread === 0) {
            return;
        }

        $latestId = Message::query()
            ->where('conversation_id', $conversationId)
            ->where('id', '>=', $fromMessageId)
            ->where('sender_user_id', '!=', $userId)
            ->whereNull('deleted_at')
            ->max('id');

        if ($latestId !== null) {
            $this->deliver([(int) $latestId], $userId, true);
        }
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
     * @return list<array{user: User, row: ConversationParticipant, conversation: Conversation, message: Message, tokens: list<DevicePushToken>}>
     */
    private function audience(array $messageIds, ?int $onlyUserId): array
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

            $senderId = (int) $message->sender_user_id;
            $hiddenBySender[$senderId] ??= UserBlock::hiddenUserIdsFor($senderId);

            foreach ($conversation->participantRows as $row) {
                $userId = (int) $row->user_id;
                if ($userId === $senderId
                    || ($onlyUserId !== null && $userId !== $onlyUserId)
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
        $tokens = DevicePushToken::query()->whereIn('user_id', $userIds)->orderBy('id')->get()->groupBy('user_id');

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
     * The app icon badge is one number per device, so it counts the unread
     * messages of every account registered on that device.
     *
     * @param  list<array<string, mixed>>  $due
     * @return array<string, int> device id => unread messages
     */
    private function badgesByDevice(array $due): array
    {
        $deviceIds = [];
        foreach ($due as $entry) {
            foreach ($entry['tokens'] as $token) {
                $deviceIds[$token->device_id] = true;
            }
        }

        $accounts = DevicePushToken::query()
            ->whereIn('device_id', array_map('strval', array_keys($deviceIds)))
            ->get(['device_id', 'user_id']);

        $unread = ConversationParticipant::query()
            ->whereIn('user_id', $accounts->pluck('user_id')->unique()->all())
            ->where('unread_count', '>', 0)
            ->groupBy('user_id')
            ->selectRaw('user_id, SUM(unread_count) as unread')
            ->pluck('unread', 'user_id');

        $badges = [];
        foreach ($accounts as $account) {
            $badges[$account->device_id] = ($badges[$account->device_id] ?? 0) + (int) ($unread[$account->user_id] ?? 0);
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
    private function pushFor(array $entry, DevicePushToken $token, int $badge): PushMessage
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
            $preview = $this->preview($message);

            if ($conversation->isGroup()) {
                $title = trim((string) $conversation->name) ?: 'Group';
                $body = $senderName !== '' ? $senderName.': '.$preview : $preview;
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

        if (MessageType::isInteractive($type)) {
            $label = match ($type) {
                MessageType::OFFER => 'Offer',
                MessageType::POLL => 'Poll',
                default => 'Event',
            };

            return $text !== '' ? Str::limit($label.': '.$text, self::PREVIEW_LENGTH) : 'New post';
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
