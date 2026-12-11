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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Builds the retrieval index of one conversation (4-03,
 * docs/design/ai-retrieval.md section 3). Run by RetrievalIndexConsumer
 * inside a pipeline job, never inside a request.
 *
 * What is indexed: the text, file name and voice transcript of messages whose
 * **sender** agreed to `retrieval_index` (consent version 2), that are not
 * deleted for everyone. Per chunk it stores an embedding and where it came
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

    /** The message was deleted for everyone: its chunks go at once. */
    public function forget(int $messageId): void
    {
        $this->store->deleteForMessage($messageId);
        DB::table('ai_retrieval_dirty')->where('message_id', $messageId)->delete();
    }

    public function indexConversation(AiPipelineRun $run): void
    {
        if (! self::enabled()) {
            return;
        }

        $conversationId = (int) $run->conversation->id;
        $settings = (array) config('gocha.ai_retrieval.index');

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
            $this->indexMessages($run, $messages);
        }

        // 2. Messages after the cursor, oldest first.
        $cursor = (int) (DB::table('ai_retrieval_cursors')->where('conversation_id', $conversationId)->value('last_message_id') ?? 0);
        $scan = max(1, (int) ($settings['scan_messages'] ?? 200));
        $messages = Message::query()
            ->with(['sender', 'transcript'])
            ->where('conversation_id', $conversationId)
            ->where('id', '>', $cursor)
            ->whereIn('type', RetrievalSources::indexableTypes())
            ->where('created_at', '>=', now()->subDays(max(1, (int) ($settings['history_days'] ?? 365))))
            ->orderBy('id')
            ->limit($scan)
            ->get();
        if ($messages->isEmpty()) {
            return;
        }

        // Whatever could not be embedded now is on the dirty list afterwards, so the
        // cursor moves on. (A refusal that stops everyone throws before this line.)
        $this->indexMessages($run, $messages);
        $this->moveCursor($conversationId, (int) $messages->last()->id);

        if ($messages->count() === $scan) {
            // More history is waiting. Getting through a full window is progress (the
            // cursor moved, so this cannot repeat), and a follow-up job carries on.
            $run->madeProgress();
            $run->leaveRest();
        }
    }

    /**
     * Bring the index in line with these messages. Afterwards each of them is
     * either up to date, or on the dirty list (no calls or time left, its
     * sender's daily budget was spent, a call failed).
     *
     * @param  Collection<int, Message>  $messages  in id order, sender and transcript loaded
     *
     * @throws AiRefusedException when the refusal stops everyone (a global or feature
     *                            budget, the breaker, the kill switch); the dirty list
     *                            and the cursor are then as they were
     */
    private function indexMessages(AiPipelineRun $run, Collection $messages): void
    {
        $conversationId = (int) $run->conversation->id;
        $chunkSettings = (array) config('gocha.ai_retrieval.chunk');
        $model = (string) config('gocha.ai_retrieval.embedding_model', 'text-embedding-3-small');
        $dimensions = max(1, (int) config('gocha.ai_retrieval.dimensions', 512));

        // Deleted for everyone: nothing of it stays in the index.
        foreach ($messages->filter(fn (Message $message) => $message->deleted_at !== null) as $message) {
            $this->forget((int) $message->id);
        }
        $live = $messages->filter(fn (Message $message) => $message->deleted_at === null)->values();

        // Only content whose sender agreed to this feature. Chunks of someone who
        // has not (or no longer) are removed here too, whatever the purge did.
        $allowed = $this->consent->filterMessages($live, AiFeature::RETRIEVAL_INDEX);
        $allowedIds = array_flip($allowed->modelKeys());
        foreach ($live as $message) {
            if (! isset($allowedIds[$message->id])) {
                $this->forget((int) $message->id);
            }
        }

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
        $skipSenders = [];
        foreach ($queue as $position => $batch) {
            $sender = $batch[0]['message']->sender;
            if (isset($skipSenders[(int) $sender->id])) {
                continue;
            }

            if (! $run->canCall()) {
                // The rest waits on the dirty list for the follow-up job.
                $run->leaveRest();
                foreach (array_slice($queue, $position) as $left) {
                    $this->putAsideAll($left, $conversationId, null, false);
                }

                return;
            }

            try {
                $vectors = $this->embed($sender, $batch, $conversationId, $run->correlationId, $dimensions);
            } catch (AiRefusedException $e) {
                if ($e->stopsEveryone()) {
                    throw $e;
                }
                // About this person only. Their daily budget: try again tomorrow (UTC).
                // Their consent, withdrawn a moment ago: nothing to keep.
                $skipSenders[(int) $sender->id] = true;
                foreach (array_slice($queue, $position) as $left) {
                    if ((int) $left[0]['message']->sender_user_id !== (int) $sender->id) {
                        continue;
                    }
                    if ($e->reason === AiRefusedException::CONSENT) {
                        DB::table('ai_retrieval_dirty')->whereIn('message_id', $this->messageIds($left))->delete();
                    } else {
                        $this->putAsideAll($left, $conversationId, now()->utc()->addDay()->startOfDay(), false);
                    }
                }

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
                    $this->putAsideAll($left, $conversationId, $retryAt, false);
                }

                return;
            }

            $run->countCall();
            DB::table('ai_retrieval_dirty')->whereIn('message_id', $this->messageIds($batch))->delete();
            if ($this->storeBatch($sender, $batch, $vectors, $conversationId, $model)) {
                $run->madeProgress();
            }
        }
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
                $this->store->replace($conversationId, (int) $message->id, (int) $sender->id, $item['source'], $item['hash'], $model, $message->created_at, $chunks);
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

        $values = ['conversation_id' => $conversationId, 'attempts' => $attempts, 'not_before' => $notBefore, 'updated_at' => now()];
        if ($existing) {
            DB::table('ai_retrieval_dirty')->where('message_id', $messageId)->update($values);
        } else {
            DB::table('ai_retrieval_dirty')->insertOrIgnore($values + ['message_id' => $messageId, 'created_at' => now()]);
        }
    }

    private function moveCursor(int $conversationId, int $messageId): void
    {
        DB::table('ai_retrieval_cursors')->updateOrInsert(
            ['conversation_id' => $conversationId],
            ['last_message_id' => $messageId, 'updated_at' => now(), 'created_at' => now()],
        );
    }
}
