<?php

namespace App\Services\Ai\Retrieval;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\Pipeline\AiConsent;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Pipeline\AiGate;
use App\Services\Ai\Pipeline\AiRefusedException;
use App\Services\Ai\Pipeline\AiReservation;
use App\Support\MessageType;
use Carbon\CarbonInterface;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * "Find it" (4-03, docs/design/ai-retrieval.md section 4): keyword and vector
 * search over one person's chats, merged. Read-only. 4-08 builds the UI on it.
 *
 * The access rule, applied on every search and never stored in the index:
 * 1. the conversations the asker is a member of **right now** are read from
 *    the database, and both searches are limited to them;
 * 2. every hit is loaded again from `messages` inside those conversations and
 *    dropped when it is deleted for everyone, deleted by the asker for
 *    themselves, or from a person blocked in either direction (the Catch Up rule);
 * 3. content of a sender who does not allow `retrieval_index` now is dropped,
 *    also from the keyword half, so a result is always safe to hand to a model.
 *
 * The index holds no text: a snippet is cut from the message when it is found.
 */
class RetrievalSearch
{
    public const HYBRID = 'hybrid';

    /** The vector half did not run (budget, breaker, pipeline off, a failed call). */
    public const KEYWORD_ONLY = 'keyword';

    public const OFF = 'off';

    public const NO_CONSENT = 'consent';

    /** `messages (conversation_id, created_at)`, from the 2026_08_27 conversations migration. */
    private const MESSAGES_CONVERSATION_INDEX = 'messages_conversation_id_created_at_index';

    /** Reciprocal rank fusion: a result's weight in each list is 1 / (RRF_K + rank). */
    private const RRF_K = 60;

    public function __construct(
        private AiConsent $consent,
        private AiGate $gate,
        private MeteredOpenAiClient $openAi,
        private VectorStore $store,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('gocha.ai_retrieval.enabled');
    }

    /**
     * @param  array{conversationId?: int|null, senderUserId?: int|null, from?: CarbonInterface|string|null, to?: CarbonInterface|string|null, types?: list<string>|null, limit?: int|null}  $filters
     * @return array{mode: string, results: list<array<string, mixed>>}
     */
    public function search(User $asker, string $query, array $filters = []): array
    {
        if (! self::enabled()) {
            return ['mode' => self::OFF, 'results' => []];
        }
        // The asker's question goes to the model and the answer is built from AI-made data.
        if (! $this->consent->canTrigger($asker, AiFeature::RETRIEVAL_INDEX)) {
            return ['mode' => self::NO_CONSENT, 'results' => []];
        }

        $settings = (array) config('gocha.ai_retrieval.search');
        $query = trim((string) preg_replace('/\s+/u', ' ', $query));
        $query = mb_substr($query, 0, max(10, (int) ($settings['max_query_chars'] ?? 300)));
        $limit = min(max(1, (int) ($filters['limit'] ?? ($settings['default_limit'] ?? 10))), max(1, (int) ($settings['max_limit'] ?? 25)));
        if (mb_strlen($query) < 2) {
            return ['mode' => self::KEYWORD_ONLY, 'results' => []];
        }

        // Membership is read now, on every search. Nothing in the index says who may see a chunk.
        $conversationIds = $this->currentConversationIds($asker);
        if (isset($filters['conversationId'])) {
            $conversationIds = array_values(array_intersect($conversationIds, [(int) $filters['conversationId']]));
        }
        if ($conversationIds === []) {
            return ['mode' => self::KEYWORD_ONLY, 'results' => []];
        }

        $hidden = UserBlock::hiddenUserIdsFor((int) $asker->id);
        $senderId = isset($filters['senderUserId']) ? (int) $filters['senderUserId'] : null;
        $from = $this->time($filters['from'] ?? null);
        $to = $this->time($filters['to'] ?? null);
        $types = array_values(array_intersect(
            RetrievalSources::indexableTypes(),
            is_array($filters['types'] ?? null) && $filters['types'] !== [] ? $filters['types'] : RetrievalSources::indexableTypes(),
        ));
        if ($types === []) {
            return ['mode' => self::KEYWORD_ONLY, 'results' => []];
        }
        $narrowed = count($types) < count(RetrievalSources::indexableTypes());

        $visible = fn () => $this->visibleMessages($asker, $conversationIds, $hidden)
            ->whereIn('type', $types)
            ->when($senderId !== null, fn (Builder $inner) => $inner->where('sender_user_id', $senderId))
            ->when($from !== null, fn (Builder $inner) => $inner->where('created_at', '>=', $from))
            ->when($to !== null, fn (Builder $inner) => $inner->where('created_at', '<=', $to));

        $terms = $this->terms($query);
        $snippetChars = max(40, (int) ($settings['snippet_chars'] ?? 200));

        // ---- vector half
        $mode = self::HYBRID;
        /** @var array<int, array{message: Message, source: string, snippet: string}> $semantic best first */
        $semantic = [];
        $vector = $this->queryVector($asker, $query);
        if ($vector === null) {
            $mode = self::KEYWORD_ONLY;
        } else {
            $semantic = $this->semanticMatches($vector, $visible, $terms, $limit, $snippetChars, new VectorQuery(
                $conversationIds,
                (string) config('gocha.ai_retrieval.embedding_model', 'text-embedding-3-small'),
                count($vector),
                $limit * 4,
                max(1, (int) ($settings['candidate_limit'] ?? 2000)),
                $hidden,
                $senderId,
                $from,
                $to,
                // A type filter is pushed into the store, so its candidate set holds only
                // chunks that can be results (not the newest chunks of any type).
                $narrowed ? RetrievalSources::sourcesFor($types) : [],
                $narrowed ? $types : [],
            ), (float) ($settings['min_similarity'] ?? 0.25));
        }

        // ---- keyword half
        $keywordMessages = $terms === [] ? collect() : $this->keywordMessages(
            $visible,
            $terms,
            max(1, (int) ($settings['keyword_limit'] ?? 200)),
            max(1, (int) ($settings['keyword_pages'] ?? 3)),
            $limit,
        );

        /** @var array<int, array{message: Message, score: float, matched: list<string>, source: string, snippet: string}> $found */
        $found = [];

        $rank = 0;
        foreach ($semantic as $messageId => $row) {
            $rank++;
            $found[$messageId] = $row + ['score' => 1 / (self::RRF_K + $rank), 'matched' => ['semantic']];
        }

        $rank = 0;
        // keywordMessages() asked canProcessMessage for each of them.
        foreach ($keywordMessages as [$message, $source, $text]) {
            $rank++;
            $weight = 1 / (self::RRF_K + $rank);
            if (isset($found[$message->id])) {
                $found[$message->id]['score'] += $weight;
                $found[$message->id]['matched'][] = 'keyword';

                continue;
            }
            $found[$message->id] = [
                'message' => $message,
                'score' => $weight,
                'matched' => ['keyword'],
                'source' => $source,
                'snippet' => $this->snippet($text, $terms, $snippetChars),
            ];
        }

        uasort($found, fn (array $a, array $b) => [$b['score'], $b['message']->id] <=> [$a['score'], $a['message']->id]);

        $results = [];
        foreach (array_slice($found, 0, $limit, true) as $row) {
            $message = $row['message'];
            $results[] = [
                'messageId' => (string) $message->id,
                'conversationId' => (int) $message->conversation_id,
                'sequence' => $message->sequence,
                'senderUserId' => (int) $message->sender_user_id,
                'type' => (string) $message->type,
                'source' => $row['source'],
                'snippet' => $row['snippet'],
                'sentAt' => $message->created_at?->toIso8601String(),
                'matched' => $row['matched'],
                'score' => round($row['score'], 6),
            ];
        }

        return ['mode' => $mode, 'results' => $results];
    }

    /**
     * The conversations the asker can open right now, read from the database
     * on every search: the same rule as the chat list and global search
     * (`listedFor`), without chats they hid or locked.
     *
     * @return list<int>
     */
    public function currentConversationIds(User $asker): array
    {
        return Conversation::query()
            ->listedFor($asker)
            ->whereHas('participantRows', fn (Builder $query) => $query
                ->where('user_id', $asker->id)
                ->where('is_hidden', false)
                ->where('is_locked', false))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Messages of those conversations the asker may see: not deleted for
     * everyone, not deleted by the asker for themselves, not from a person
     * blocked in either direction. The same rule as the Catch Up prompt.
     *
     * @param  list<int>  $conversationIds
     * @param  list<int>  $hidden
     * @return Builder<Message>
     */
    private function visibleMessages(User $asker, array $conversationIds, array $hidden): Builder
    {
        return Message::query()
            ->whereIn('conversation_id', $conversationIds)
            ->whereNull('deleted_at')
            ->whereDoesntHave('hides', fn (Builder $query) => $query->where('user_id', $asker->id))
            ->when($hidden !== [], fn (Builder $query) => $query->whereNotIn('sender_user_id', $hidden));
    }

    /**
     * The asker's question as a unit vector, through the gate (their consent,
     * the breaker, their budget). Null when the call may not run or failed:
     * the search then answers from keywords alone.
     *
     * @return list<float>|null
     */
    private function queryVector(User $asker, string $query): ?array
    {
        $correlationId = 'ai-retrieval-'.Str::uuid()->toString();
        $dimensions = max(1, (int) config('gocha.ai_retrieval.dimensions', 512));

        try {
            $result = $this->gate->runEmbedding(
                AiFeature::ASSISTANT_CHAT,
                $asker,
                fn (AiReservation $reservation) => $this->openAi->embeddingsFor($reservation, [$query], 'retrieval-query', $dimensions),
                null,
                $correlationId,
                AiGate::inputBytes([$query]),
            );
        } catch (AiRefusedException $e) {
            return null;
        } catch (Exception $e) {
            Log::warning('gocha.ai_retrieval.query_embed_failed', [
                'correlation_id' => $correlationId,
                'user_id' => (int) $asker->id,
                'error' => trim(preg_replace('/\s+/', ' ', $e->getMessage()) ?? ''),
            ]);

            return null;
        }

        $vector = $result->json['vectors'][0] ?? null;

        return is_array($vector) && $vector !== [] ? VectorMath::normalize($vector) : null;
    }

    /**
     * The vector half: the store's nearest chunks, each checked against the
     * messages table again (deleted, hidden, blocked, filters, sender consent)
     * and against its source text (changed since it was indexed). When those
     * checks leave fewer than $limit and the store had more to give, it is
     * asked again for more neighbours, up to `limit * 50` (at most 500), so
     * dropped hits do not starve the result.
     *
     * @param  callable(): Builder<Message>  $visible
     * @param  list<string>  $terms
     * @return array<int, array{message: Message, source: string, snippet: string}> message id => match, best first
     */
    private function semanticMatches(array $vector, callable $visible, array $terms, int $limit, int $snippetChars, VectorQuery $query, float $minimum): array
    {
        $ceiling = min(500, $limit * 50);
        $want = $query->limit;
        while (true) {
            $hits = $this->store->nearest($vector, $query->withLimit($want));
            $returned = count($hits);
            $hits = array_values(array_filter($hits, fn (VectorHit $hit) => $hit->score >= $minimum));
            // Best first: once one hit is under the floor, every further neighbour is too.
            $moreAboveFloor = $returned >= $want && count($hits) === $returned;

            $messages = $hits === []
                ? collect()
                : $visible()->with(['sender', 'transcript'])->whereIn('id', array_values(array_unique(array_map(fn (VectorHit $hit) => $hit->messageId, $hits))))->get()->keyBy('id');

            $matches = [];
            foreach ($hits as $hit) {
                $message = $messages->get($hit->messageId);
                if (! $message instanceof Message || isset($matches[$hit->messageId]) || ! $this->consent->canProcessMessage($message, AiFeature::RETRIEVAL_INDEX)) {
                    continue;
                }
                $text = RetrievalSources::textsOf($message)[$hit->source] ?? null;
                // The source changed since it was indexed: the vector no longer describes it.
                if ($text === null || ! hash_equals($hit->contentHash, RetrievalSources::hash($text))) {
                    continue;
                }
                $matches[$hit->messageId] = [
                    'message' => $message,
                    'source' => $hit->source,
                    'snippet' => $this->snippet(mb_substr($text, $hit->charStart, $hit->charLength), $terms, $snippetChars),
                ];
            }

            // Enough, nothing more above the floor, or the bound: done.
            if (count($matches) >= $limit || ! $moreAboveFloor || $want >= $ceiling) {
                return $matches;
            }
            $want = min($ceiling, $want * 4);
        }
    }

    /**
     * Plain text search of message text and file names (transcripts are
     * encrypted at rest and are only found by the vector half). Best first:
     * more of the question's words, then newer.
     *
     * Newest first by `created_at`, so MariaDB reads the asker's conversations
     * through the (conversation_id, created_at) index instead of walking the
     * whole table backwards by primary key (PR #114 review, H1). A page holds
     * $pageSize matches; when the checks after SQL leave fewer than $want, the
     * next older page is read, at most $pages in all.
     *
     * @param  callable(): Builder<Message>  $visible
     * @param  list<string>  $terms
     * @return Collection<int, array{0: Message, 1: string, 2: string}> message, source, matched text
     */
    private function keywordMessages(callable $visible, array $terms, int $pageSize, int $pages, int $want): Collection
    {
        $scored = [];
        $last = null;
        for ($page = 0; $page < $pages; $page++) {
            $messages = $this->keywordQuery($visible(), $terms)
                ->when($last !== null, fn (Builder $older) => $older
                    ->where('created_at', '<=', $last->created_at)
                    ->where(fn (Builder $before) => $before
                        ->where('created_at', '<', $last->created_at)
                        ->orWhere('id', '<', $last->id)))
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit($pageSize)
                ->get();

            foreach ($messages as $message) {
                if (! $this->consent->canProcessMessage($message, AiFeature::RETRIEVAL_INDEX)) {
                    continue;
                }
                $best = null;
                foreach (RetrievalSources::textsOf($message->setRelation('transcript', null)) as $source => $text) {
                    $count = 0;
                    foreach ($terms as $term) {
                        if (mb_stripos($text, $term) !== false) {
                            $count++;
                        }
                    }
                    if ($count > 0 && ($best === null || $count > $best[0])) {
                        $best = [$count, $source, $text];
                    }
                }
                // The LIKE on metadata can match another key than the file name.
                if ($best !== null) {
                    $scored[] = [$best[0], $message, $best[1], $best[2]];
                }
            }

            if (count($scored) >= $want || $messages->count() < $pageSize) {
                break;
            }
            $last = $messages->last();
        }
        usort($scored, fn (array $a, array $b) => [$b[0], $b[1]->id] <=> [$a[0], $a[1]->id]);

        return collect($scored)->map(fn (array $row) => [$row[1], $row[2], $row[3]]);
    }

    /**
     * The keyword condition: any of the words in the text, or in a file message's metadata.
     *
     * @param  Builder<Message>  $visible
     * @param  list<string>  $terms
     * @return Builder<Message>
     */
    private function keywordQuery(Builder $visible, array $terms): Builder
    {
        // Sender consent in SQL, so the LIMIT counts only usable rows (each row is
        // still asked again in PHP).
        $query = $this->consent->whereSenderAllows($visible, AiFeature::RETRIEVAL_INDEX);
        // MariaDB: read `messages` through the asker's conversation range. Without
        // the hint the optimizer may start from `users` (the consent subquery) and
        // walk every message of every consenting person, or walk the primary key
        // backwards (PR #114 review; AiRetrievalQueryPlanTest).
        if (in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $query->forceIndex(self::MESSAGES_CONVERSATION_INDEX);
        }

        return $query
            ->with('sender')
            ->where(function (Builder $any) use ($terms) {
                foreach ($terms as $term) {
                    $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
                    $any->orWhereRaw("body LIKE ? ESCAPE '!'", [$like])
                        ->orWhere(fn (Builder $file) => $file
                            ->where('type', MessageType::FILE)
                            ->whereRaw("metadata LIKE ? ESCAPE '!'", [$like]));
                }
            });
    }

    /**
     * The question's words: at least two characters, at most eight, longest first.
     *
     * @return list<string>
     */
    private function terms(string $query): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_values(array_unique(array_filter($words, fn (string $word) => mb_strlen($word) >= 2)));
        usort($words, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        return array_slice($words, 0, 8);
    }

    /**
     * At most $max characters of the text, around the first of the question's words when one is in it.
     *
     * @param  list<string>  $terms
     */
    private function snippet(string $text, array $terms, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        $at = 0;
        foreach ($terms as $term) {
            $position = mb_stripos($text, $term);
            if ($position !== false) {
                $at = $position;
                break;
            }
        }
        $start = max(0, min($at - intdiv($max, 4), mb_strlen($text) - $max));

        return ($start > 0 ? '…' : '').trim(mb_substr($text, $start, $max)).($start + $max < mb_strlen($text) ? '…' : '');
    }

    private function time(mixed $value): ?CarbonInterface
    {
        if ($value instanceof CarbonInterface) {
            return $value;
        }
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (Exception $e) {
            return null;
        }
    }
}
