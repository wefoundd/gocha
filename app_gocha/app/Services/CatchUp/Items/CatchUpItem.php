<?php

namespace App\Services\CatchUp\Items;

/**
 * One "needs attention" or "follow up" entry of the Catch Up tab (4-05).
 * The contract between a source (today the briefs, from 4-06 a detector)
 * and GET /api/catch-up. The app renders exactly these fields.
 */
final class CatchUpItem
{
    public const NEEDS_ATTENTION = 'needs_attention';

    public const FOLLOW_UP = 'follow_up';

    /**
     * @param  string  $id  stable for the same item across reads (the app merges by it)
     * @param  int|null  $messageId  the message it comes from; null only for briefs written before 4-05
     * @param  string  $priority  high|medium|low, for ordering and tone
     */
    public function __construct(
        public readonly string $id,
        public readonly string $kind,
        public readonly string $reason,
        public readonly int $conversationId,
        public readonly ?int $messageId,
        public readonly string $priority = 'medium',
    ) {
    }
}
