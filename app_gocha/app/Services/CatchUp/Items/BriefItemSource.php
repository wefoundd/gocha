<?php

namespace App\Services\CatchUp\Items;

use App\Models\CatchUpBrief;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * 4-05: the items the Catch Up brief of each chat produced
 * (`catch_up_briefs.items`, validated against that chat's prompt when
 * written). Only a brief written before 4-05 (`items` NULL) shows its
 * `attention` strings, as "needs attention" without a message to jump to, as
 * the tab always did. A 4-05 brief (`items` is a list, maybe empty) never
 * does: its `attention` column is only for older app builds, and an answer's
 * own `attention` strings were never checked against the prompt (PR #118
 * review).
 */
class BriefItemSource implements CatchUpItemSource
{
    public function itemsFor(User $reader, Collection $briefs): array
    {
        $items = [];
        foreach ($briefs as $brief) {
            $priority = strtolower((string) $brief->priority);

            if (is_array($brief->items)) {
                foreach (array_values($brief->items) as $index => $item) {
                    $kind = is_array($item) ? ($item['kind'] ?? null) : null;
                    $reason = is_array($item) ? trim((string) ($item['reason'] ?? '')) : '';
                    $messageId = is_array($item) ? (int) ($item['messageId'] ?? 0) : 0;
                    if (! in_array($kind, [CatchUpItem::NEEDS_ATTENTION, CatchUpItem::FOLLOW_UP], true) || $reason === '' || $messageId <= 0) {
                        continue;
                    }
                    $items[] = new CatchUpItem($brief->id.':'.$index, $kind, $reason, (int) $brief->conversation_id, $messageId, $priority);
                }

                continue;
            }

            foreach (array_values($brief->attention ?? []) as $index => $text) {
                if (is_string($text) && trim($text) !== '') {
                    // Same id as the shipped `attention` list, so old and new lists line up.
                    $items[] = new CatchUpItem($brief->id.':'.$index, CatchUpItem::NEEDS_ATTENTION, trim($text), (int) $brief->conversation_id, null, $priority);
                }
            }
        }

        return $items;
    }
}
