<?php

namespace App\Services\Ai\Retrieval;

use App\Models\Message;
use App\Models\User;
use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\Pipeline\AiConsent;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Pipeline\AiGate;
use App\Services\Ai\Pipeline\AiPipelineRun;
use App\Services\Ai\Pipeline\AiRefusedException;
use App\Services\Ai\Pipeline\AiReservation;
use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Builds the retrieval index of one conversation (4-03,
 * docs/design/ai-retrieval.md section 3). Run by RetrievalIndexConsumer
 * inside a pipeline job, never inside a request.
 *
 * What is indexed: the text, file name and voice transcript of messages whose
 * **sender** agreed to `retrieval_index` (consent version 2), sent **after** they
 * agreed (unless `index_before_consent` is on), that are not deleted for
 * everyone. Per chunk it stores an embedding and where it came
 * from; no text, and no list of who may read it. Every embeddings call goes
 * through AiGate::runEmbedding and is paid from the sender's daily budget.
 *
 * Safe to run twice: a source whose text did not change is skipped without a call.
 */
class RetrievalIndexer
{
    public function __construct(
        private AiConsent $consent,
        private AiGate $gate,
        private MeteredOpenAiClient $openAi,
        private VectorStore $store,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('gocha.ai_retrieval.enabled') && (bool) config('gocha.ai_pipeline.enabled');
    }

    /**
     * A message changed after it was sent (a transcript arrived, a post was
     * edited): look at it again in the next job. One small write, no model call.
     */
    public function markDirty(Message $message): bool
    {
        if (! self::enabled() || ! in_array((string) $message->type, RetrievalSources::indexableTypes(), true)) {
            return false;
        }

        // A fresh start: the content changed, so earlier failed attempts no longer count.
        DB::table('ai_retrieval_dirty')->where('message_id', $message->id)->delete();
        $this->putAside((int) $message->id, (int) $message->conversation_id, null, false);

        return true;
    }

    /**
     * Index messages sent before their sender agreed to the wording the index
     * needs? Off by default (owner decision until the lawyer rules,
     * docs/design/ai-retrieval.md section 5).
     */
    public static function indexBeforeConsent(): bool
    {
        return (bool) config('gocha.ai_retrieval.index.index_before_consent', false);
    }

    /** The message was deleted for everyone: its chunks go at once. */
    public function forget(int $messageId): void
    {
        $this->forgetMany([$messageId]);
    }

    /** @param  list<int>  $messageIds */
    private function forgetMany(array $messageIds): void
    {
        if ($messageIds === []) {
            return;
        }
        $this->store->deleteForMessages($messageIds);
        foreach (array_chunk($messageIds, 500) as $ids) {
            DB::table('ai_retrieval_dirty')->whereIn('message_id', $ids)->delete();
        }
    }

    public function indexConversation(AiPipelineRun $run): void
    {
        if (! self::enabled()) {
            return;
        }

        $conversationId = (int) $run->conversation->id;
        $settings = (array) config('gocha.ai_retrieval.index');

        // Senders refused for themselves (their daily budget) in this job: the rest
        // of their messages waits for the time set for them, not for a follow-up.
        $refused = [];

        // 1. Messages put aside earlier.
        $dirtyIds = DB::table('ai_retrieval_dirty')
            ->where('conversation_id', $conversationId)
            ->where(fn ($query) => $query->whereNull('not_before')->orWhere('not_before', '<=', now()))
            ->orderBy('message_id')
            ->limit(50)
            ->pluck('message_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if ($dirtyIds !== []) {
            $messages = Message::query()->with(['sender', 'transcript'])->whereIn('id', $dirtyIds)->orderBy('id')->get();
            // Rows whose message is gone.
            DB::table('ai_retrieval_dirty')->whereIn('message_id', $dirtyIds)->whereNotIn('message_id', $messages->modelKeys())->delete();
            $this->indexMessages($run, $messages, $refused);
        }

        // 2. Messages after the cursor, a window of `scan_messages` sequence numbers at
        // a time, walked through the (conversation_id, sequence) index. Each window
        // reads at most that many rows, however old the conversation is.
        $scan = max(1, (int) ($settings['scan_messages'] ?? 200));
        $maxWindows = max(1, (int) ($settings['max_empty_windows'] ?? 10));
        $cutoff = now()->subDays(max(1, (int) ($settings['history_days'] ?? 365)));
        $last = (int) (Message::query()->where('conversation_id', $conversationId)->max('sequence') ?? 0);
        $cursor = (int) (DB::table('ai_retrieval_cursors')->where('conversation_id', $conversationId)->value('last_sequence') ?? 0);
        if ($cursor >= $last) {
            return;
        }

        // Nothing older than `history_days`: start at the first message inside it
        // (one row through the (conversation_id, created_at) index).
        $first = Message::query()
            ->where('conversation_id', $conversationId)
            ->where('created_at', '>=', $cutoff)
            ->whereNotNull('sequence')
            ->orderBy('created_at')
            ->orderBy('id')
            ->value('sequence');
        if ($first === null) {
            $this->moveCursor($conversationId, $last);

            return;
        }
        $cursor = max($cursor, (int) $first - 1);

        for ($window = 0; $window < $maxWindows && $cursor < $last; $window++) {
            $end = min($last, $cursor + $scan);
            $messages = Message::query()
                ->with(['sender', 'transcript'])
                ->where('conversation_id', $conversationId)
                ->where('sequence', '>', $cursor)
                ->where('sequence', '<=', $end)
                ->whereIn('type', RetrievalSources::indexableTypes())
                ->where('created_at', '>=', $cutoff)
                ->orderBy('sequence')
                ->get();

            // Whatever could not be embedded now is on the dirty list afterwards, so the
            // cursor moves on. (A refusal that stops everyone throws before the move.)
            $hadWork = $messages->isNotEmpty() && $this->indexMessages($run, $messages, $refused);
            $this->moveCursor($conversationId, $end);
            $cursor = $end;

            if ($hadWork) {
                // One window with real work per job; the rest is for a follow-up job,
                // which is queued only when this one stored something (madeProgress).
                break;
            }
            // Nothing to embed in it (emoji, calls, senders who did not agree): no
            // call was made, so the next window is looked at in this job. Such a
            // window is not progress and never queues a follow-up on its own.
        }

        if ($cursor < $last) {
            $run->leaveRest();
        }
    }

    /**
     * Bring the index in line with these messages. Afterwards each of them is
     * either up to date, or on the dirty list (no calls or time left, its
     * sender's daily budget was spent, a call failed).
     *
     * @param  Collection<int, Message>  $messages  in id order, sender and transcript loaded
     * @param  array<int, string>  $skipSenders  sender id => reason, for senders refused for
     *                                           themselves earlier in this job; filled here
     * @return bool whether any of them needed an embedding (work was found,
     *              whether or not it could be done now)
     *
     * @throws AiRefusedException when the refusal stops everyone (a global or feature
     *                            budget, the breaker, the kill switch); the dirty list
     *                            and the cursor are then as they were
     */
    private function indexMessages(AiPipelineRun $run, Collection $messages, array &$skipSenders): bool
    {
        $conversationId = (int) $run->conversation->id;
        $chunkSettings = (array) config('gocha.ai_retrieval.chunk');
        $model = (string) config('gocha.ai_retrieval.embedding_model', 'text-embedding-3-small');
        $dimensions = max(1, (int) config('gocha.ai_retrieval.dimensions', 512));

        $live = $messages->filter(fn (Message $message) => $message->deleted_at === null)->values();

        // Only content whose sender agreed to this feature, and (unless the owner
        // allowed a backfill) only what they sent after agreeing. Deleted messages,
        // and chunks of someone who has not or no longer agreed, are removed here
        // too, whatever the purge did.
        $allowed = self::indexBeforeConsent()
            ? $this->consent->filterMessages($live, AiFeature::RETRIEVAL_INDEX)
            : $this->consent->filterMessagesSentSinceAgreement($live, AiFeature::RETRIEVAL_INDEX);
        $this->forgetMany(array_values(array_diff($messages->modelKeys(), $allowed->modelKeys())));

        // What needs an embedding: per message and source, unless the stored hash still matches.
        $stored = DB::table('ai_retrieval_chunks')
            ->whereIn('message_id', $allowed->modelKeys())
            ->where('model', $model)
            ->where('dimensions', $dimensions)
            ->select(['message_id', 'source', 'content_hash'])
            ->distinct()
            ->get()
            ->mapWithKeys(fn (object $row) => [$row->message_id.'|'.$row->source => (string) $row->content_hash]);

        $bySender = [];
        $pending = [];
        foreach ($allowed as $message) {
            if (! $message->sender instanceof User) {
                continue;
            }
            $texts = RetrievalSources::textsOf($message);
            foreach ([RetrievalSources::BODY, RetrievalSources::FILE_NAME, RetrievalSources::TRANSCRIPT] as $source) {
                $text = $texts[$source] ?? null;
                if ($text === null || mb_strlen(trim($text)) < (int) ($chunkSettings['min_chars'] ?? 12)) {
                    // A source that is gone or too short (a transcript was removed) leaves no chunks behind.
                    if ($stored->has($message->id.'|'.$source)) {
                        $this->store->deleteForMessage((int) $message->id, $source);
                    }

                    continue;
                }
                $hash = RetrievalSources::hash($text);
                if (($stored[$message->id.'|'.$source] ?? null) === $hash) {
                    continue;
                }
                $pieces = TextChunker::chunk($text, (int) ($chunkSettings['max_chars'] ?? 800), (int) ($chunkSettings['overlap_chars'] ?? 100));
                if ($pieces !== []) {
                    $bySender[(int) $message->sender_user_id][] = ['message' => $message, 'source' => $source, 'hash' => $hash, 'pieces' => $pieces];
                    $pending[(int) $message->id] = true;
                }
            }
        }

        // Up to date, deleted or not allowed: no reason to look at them again.
        $settled = array_values(array_diff($messages->modelKeys(), array_keys($pending)));
        if ($settled !== []) {
            DB::table('ai_retrieval_dirty')->whereIn('message_id', $settled)->delete();
        }

        // One call per sender and batch: the sender's own daily budget pays for their content.
        $batchSize = max(1, (int) config('gocha.ai_retrieval.index.batch_chunks', 64));
        $queue = [];
        foreach ($bySender as $items) {
            foreach ($this->batches($items, $batchSize) as $batch) {
                $queue[] = $batch;
            }
        }

        $retryAt = now()->addMinutes(max(1, (int) config('gocha.ai_retrieval.index.retry_minutes', 30)));
        foreach ($queue as $position => $batch) {
            $sender = $batch[0]['message']->sender;
            if (isset($skipSenders[(int) $sender->id])) {
                // Refused earlier in this job: the same answer, without asking again.
                $this->setAsideRefused($batch, $conversationId, $skipSenders[(int) $sender->id]);

                continue;
            }

            if (! $run->canCall()) {
                // The rest waits on the dirty list for the follow-up job. A sender
                // refused earlier in this job keeps what their refusal set (their
                // daily budget: the next UTC day), never "as soon as possible".
                $run->leaveRest();
                foreach (array_slice($queue, $position) as $left) {
                    $reason = $skipSenders[(int) $left[0]['message']->sender_user_id] ?? null;
                    $reason === null
                        ? $this->putAsideAll($left, $conversationId, null, false)
                        : $this->setAsideRefused($left, $conversationId, $reason);
                }

                return true;
            }

            try {
                $vectors = $this->embed($sender, $batch, $conversationId, $run->correlationId, $dimensions);
            } catch (AiRefusedException $e) {
                if ($e->stopsEveryone()) {
                    throw $e;
                }
                // About this person only, for the rest of this job (their later
                // batches are handled by the check at the top of the loop).
                $skipSenders[(int) $sender->id] = $e->reason;
                $this->setAsideRefused($batch, $conversationId, $e->reason);

                continue;
            } catch (Exception $e) {
                // A call was made or tried: it counts against the job and is no progress.
                // The provider is probably unwell, so the job stops instead of failing on.
                $run->countCall();
                Log::warning('gocha.ai_retrieval.embed_failed', [
                    'correlation_id' => $run->correlationId,
                    'conversation_id' => $conversationId,
                    'sender_id' => (int) $sender->id,
                    'error' => trim(preg_replace('/\s+/', ' ', $e->getMessage()) ?? ''),
                ]);
                $this->putAsideAll($batch, $conversationId, $retryAt, true);
                foreach (array_slice($queue, $position + 1) as $left) {
                    $reason = $skipSenders[(int) $left[0]['message']->sender_user_id] ?? null;
                    $reason === null
                        ? $this->putAsideAll($left, $conversationId, $retryAt, false)
                        : $this->setAsideRefused($left, $conversationId, $reason);
                }

                return true;
            }

            $run->countCall();
            DB::table('ai_retrieval_dirty')->whereIn('message_id', $this->messageIds($batch))->delete();
            if ($this->storeBatch($sender, $batch, $vectors, $conversationId, $model)) {
                $run->madeProgress();
            }
        }

        return $queue !== [];
    }

    /**
     * One embeddings call for one sender's chunks, through the gate: the
     * sender's consent, the breaker and the budgets are checked there.
     *
     * @param  list<array{message: Message, source: string, hash: string, pieces: list<array{start: int, length: int, text: string}>}>  $batch
     * @return list<list<float>> one vector per piece, in order
     */
    private function embed(User $sender, array $batch, int $conversationId, string $correlationId, int $dimensions): array
    {
        $inputs = [];
        foreach ($batch as $item) {
            foreach ($item['pieces'] as $piece) {
                $inputs[] = $piece['text'];
            }
        }

        $result = $this->gate->runEmbedding(
            AiFeature::RETRIEVAL_INDEX,
            $sender,
            fn (AiReservation $reservation) => $this->openAi->embeddingsFor($reservation, $inputs, 'retrieval-index', $dimensions),
            $conversationId,
            $correlationId,
            AiGate::inputBytes($inputs),
        );

        return $result->json['vectors'];
    }

    /**
     * Store the vectors, unless the sender withdrew or the message was deleted
     * while the model was answering. The sender's row is locked until the
     * commit, so a withdrawal saved meanwhile waits and its purge then removes
     * what was stored.
     *
     * @param  list<array{message: Message, source: string, hash: string, pieces: list<array{start: int, length: int, text: string}>}>  $batch
     * @param  list<list<float>>  $vectors
     */
    private function storeBatch(User $sender, array $batch, array $vectors, int $conversationId, string $model): bool
    {
        return DB::transaction(function () use ($sender, $batch, $vectors, $conversationId, $model) {
            if (! $this->consent->stillAllowsContentOf([(int) $sender->id], AiFeature::RETRIEVAL_INDEX, true)) {
                return false;
            }
            // They may have withdrawn and agreed again during the call: the agreement
            // time is read again (the row is locked now) for the "sent after agreeing" rule.
            $since = self::indexBeforeConsent()
                ? null
                : $this->consent->contentCoveredSince(User::query()->whereKey($sender->id)->lockForUpdate()->first(), AiFeature::RETRIEVAL_INDEX);
            if (! self::indexBeforeConsent() && $since === null) {
                return false;
            }

            $ids = array_values(array_unique(array_map(fn (array $item) => (int) $item['message']->id, $batch)));
            $alive = array_flip(Message::query()->whereIn('id', $ids)->whereNull('deleted_at')->lockForUpdate()->pluck('id')->all());

            $position = 0;
            $storedAny = false;
            foreach ($batch as $item) {
                $chunks = [];
                foreach ($item['pieces'] as $index => $piece) {
                    $chunks[] = [
                        'chunk_index' => $index,
                        'char_start' => $piece['start'],
                        'char_length' => $piece['length'],
                        'vector' => VectorMath::normalize($vectors[$position++]),
                    ];
                }
                $message = $item['message'];
                if (! isset($alive[$message->id])) {
                    continue;
                }
                if ($since !== null && ($message->created_at === null || $message->created_at->lessThan($since))) {
                    continue;
                }
                $this->store->replace($conversationId, (int) $message->id, (int) $sender->id, (string) $message->type, $item['source'], $item['hash'], $model, $message->created_at, $chunks);
                $storedAny = true;
            }

            return $storedAny;
        });
    }

    /**
     * Whole sources per call, at most $size chunks (a single source with more
     * chunks than that is one call of its own).
     *
     * @param  list<array{message: Message, source: string, hash: string, pieces: list<array<string, mixed>>}>  $items
     * @return list<list<array{message: Message, source: string, hash: string, pieces: list<array<string, mixed>>}>>
     */
    private function batches(array $items, int $size): array
    {
        $batches = [];
        $current = [];
        $count = 0;
        foreach ($items as $item) {
            $pieces = count($item['pieces']);
            if ($current !== [] && $count + $pieces > $size) {
                $batches[] = $current;
                $current = [];
                $count = 0;
            }
            $current[] = $item;
            $count += $pieces;
        }
        if ($current !== []) {
            $batches[] = $current;
        }

        return $batches;
    }

    /**
     * A batch of a sender the gate refused for themselves. Their daily budget:
     * try again on the next UTC day. Their consent (withdrawn a moment ago):
     * nothing to keep, so off the dirty list.
     *
     * @param  list<array{message: Message}>  $batch
     */
    private function setAsideRefused(array $batch, int $conversationId, string $reason): void
    {
        if ($reason === AiRefusedException::CONSENT) {
            DB::table('ai_retrieval_dirty')->whereIn('message_id', $this->messageIds($batch))->delete();

            return;
        }
        $this->putAsideAll($batch, $conversationId, now()->utc()->addDay()->startOfDay(), false);
    }

    /**
     * @param  list<array{message: Message}>  $batch
     * @return list<int>
     */
    private function messageIds(array $batch): array
    {
        return array_values(array_unique(array_map(fn (array $item) => (int) $item['message']->id, $batch)));
    }

    /** @param  list<array{message: Message}>  $batch */
    private function putAsideAll(array $batch, int $conversationId, ?\DateTimeInterface $notBefore, bool $failed): void
    {
        foreach ($this->messageIds($batch) as $messageId) {
            $this->putAside($messageId, $conversationId, $notBefore, $failed);
        }
    }

    /**
     * Add the message to the dirty list, or keep it there. A failed attempt
     * counts; after `max_attempts` the message is given up (its next change, or
     * `gocha:ai-retrieval reindex`, picks it up again).
     */
    private function putAside(int $messageId, int $conversationId, ?\DateTimeInterface $notBefore, bool $failed): void
    {
        $existing = DB::table('ai_retrieval_dirty')->where('message_id', $messageId)->first();
        $attempts = (int) ($existing->attempts ?? 0) + ($failed ? 1 : 0);
        if ($failed && $attempts >= max(1, (int) config('gocha.ai_retrieval.index.max_attempts', 5))) {
            DB::table('ai_retrieval_dirty')->where('message_id', $messageId)->delete();

            return;
        }

        // "Try again soon" never brings forward a later time already set (a
        // sender's daily budget: their next UTC day). markDirty() clears the row
        // first, so a changed message still starts afresh.
        if ($existing && $existing->not_before !== null && ! $failed
            && ($notBefore === null || Carbon::parse($existing->not_before)->greaterThan($notBefore))
            && Carbon::parse($existing->not_before)->isFuture()) {
            $notBefore = Carbon::parse($existing->not_before);
        }

        $values = ['conversation_id' => $conversationId, 'attempts' => $attempts, 'not_before' => $notBefore, 'updated_at' => now()];
        if ($existing) {
            DB::table('ai_retrieval_dirty')->where('message_id', $messageId)->update($values);
        } else {
            DB::table('ai_retrieval_dirty')->insertOrIgnore($values + ['message_id' => $messageId, 'created_at' => now()]);
        }
    }

    private function moveCursor(int $conversationId, int $sequence): void
    {
        DB::table('ai_retrieval_cursors')->updateOrInsert(
            ['conversation_id' => $conversationId],
            ['last_sequence' => $sequence, 'updated_at' => now(), 'created_at' => now()],
        );
    }
}
