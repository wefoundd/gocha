<?php

namespace App\Http\Controllers\Api;

use App\Services\Ai\Pipeline\AiConsent;
use App\Http\Controllers\Controller;
use App\Models\CatchUpBrief;
use App\Models\CatchUpOverview;
use App\Services\CatchUp\Items\BriefItemSource;
use App\Services\CatchUp\Items\CatchUpItem;
use App\Services\CatchUp\Items\CatchUpItemSource;
use App\Services\CatchUp\Items\CatchUpItemVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/catch-up.
 *
 * Shipped fields, kept for older app builds: `briefing`, `generatedAt`,
 * `attention` [{id, conversationId, tone, text}] and `conversations`
 * [{id, name, avatarUrl, avatarLabel, unreadCount, priority, summary, plans}].
 *
 * 4-05 adds (schemaVersion 2): `overall` {summary, generatedAt,
 * conversationCount} or null, `needsAttention` and `followUp`
 * [{id, kind, reason, conversationId, conversationName, messageId, tone}],
 * and per conversation `isGroup`, `generatedAt`, `needsAttentionCount`,
 * `followUpCount`. Items come from the configured CatchUpItemSource and are
 * checked against what the reader can see now (CatchUpItemVisibility).
 */
class CatchUpController extends Controller
{
    public const SCHEMA_VERSION = 2;

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $consent = app(AiConsent::class);

        // Summaries are AI output; users who turned AI off get none (guideline 5.1.2).
        if (! $consent->canShowOutputTo($user, AiConsent::CATCH_UP)) {
            return response()->json([
                'briefing' => '',
                'generatedAt' => null,
                'attention' => [],
                'conversations' => [],
                'aiFeaturesEnabled' => false,
                'schemaVersion' => self::SCHEMA_VERSION,
                'overall' => null,
                'needsAttention' => [],
                'followUp' => [],
            ]);
        }

        $briefs = CatchUpBrief::query()
            ->where('user_id', $user->id)
            ->with(['conversation.participants', 'conversation.participantRows'])
            ->get()
            ->filter(fn (CatchUpBrief $brief) => $brief->conversation !== null)
            ->values();

        $items = app(CatchUpItemVisibility::class)->filter(
            $user,
            $this->itemSource()->itemsFor($user, $briefs),
        );
        $itemsByBrief = [];
        foreach ($items as $item) {
            $itemsByBrief[$item->conversationId][] = $item;
        }

        $attention = [];
        $needsAttention = [];
        $followUp = [];
        $conversations = [];
        $latestGenerated = null;

        foreach ($briefs as $brief) {
            $conversation = $brief->conversation;

            if ($brief->generated_at && ($latestGenerated === null || $brief->generated_at->gt($latestGenerated))) {
                $latestGenerated = $brief->generated_at;
            }

            $other = ($conversation->isGroup() || $conversation->isBroadcast())
                ? null
                : $conversation->otherParticipant($user);
            $displayName = $conversation->displayNameFor($user);
            $participantRow = $conversation->participantRows
                ->firstWhere('user_id', $user->id);
            $unread = (int) ($participantRow?->unread_count ?? 0);
            $priority = $this->displayPriority($brief->priority);
            $chatItems = $itemsByBrief[(int) $conversation->id] ?? [];

            foreach ($chatItems as $item) {
                $tone = $item->kind === CatchUpItem::FOLLOW_UP
                    ? 'info'
                    : ($item->priority === 'high' ? 'critical' : 'warning');
                $row = [
                    'id' => $item->id,
                    'kind' => $item->kind,
                    'reason' => $item->reason,
                    'conversationId' => (int) $conversation->id,
                    'conversationName' => $displayName,
                    'messageId' => $item->messageId !== null ? (string) $item->messageId : null,
                    'tone' => $tone,
                    'rank' => $this->rank($item->priority),
                ];
                if ($item->kind === CatchUpItem::FOLLOW_UP) {
                    $followUp[] = $row;
                } else {
                    $needsAttention[] = $row;
                }

                // Shipped list: the same items, still only shown when visible now.
                $attention[] = [
                    'id' => $item->id,
                    'conversationId' => (int) $conversation->id,
                    'tone' => $item->priority === 'high' ? 'critical' : 'warning',
                    'text' => $item->reason,
                ];
            }

            $conversations[] = [
                'id' => $conversation->id,
                'name' => $displayName,
                'avatarUrl' => $other?->avatarUrl(),
                'avatarLabel' => $this->avatarLabel($displayName),
                'unreadCount' => $unread,
                'priority' => $priority,
                'summary' => $brief->summary,
                'plans' => $this->formatPlans($brief->plans ?? []),
                'isGroup' => $conversation->isGroup(),
                'generatedAt' => $brief->generated_at?->toIso8601String(),
                'needsAttentionCount' => count(array_filter($chatItems, fn (CatchUpItem $item) => $item->kind !== CatchUpItem::FOLLOW_UP)),
                'followUpCount' => count(array_filter($chatItems, fn (CatchUpItem $item) => $item->kind === CatchUpItem::FOLLOW_UP)),
            ];
        }

        usort($conversations, function (array $left, array $right): int {
            $rank = ['High' => 0, 'Medium' => 1, 'Low' => 2];
            $priorityCmp = ($rank[$left['priority']] ?? 9) <=> ($rank[$right['priority']] ?? 9);
            if ($priorityCmp !== 0) {
                return $priorityCmp;
            }

            $unreadCmp = $right['unreadCount'] <=> $left['unreadCount'];
            if ($unreadCmp !== 0) {
                return $unreadCmp;
            }

            return strcasecmp($left['name'], $right['name']);
        });

        $overall = $this->overall($user, $consent, $briefs->count());
        $legacyBriefing = $this->briefingText($attention, $conversations);

        return response()->json([
            // Older builds show this line as the briefing: the overall summary when there is one.
            'briefing' => $overall['summary'] ?? $legacyBriefing,
            'generatedAt' => $latestGenerated?->toIso8601String(),
            'attention' => $attention,
            'conversations' => array_values($conversations),
            'schemaVersion' => self::SCHEMA_VERSION,
            'overall' => $overall,
            'needsAttention' => $this->sortItems($needsAttention),
            'followUp' => $this->sortItems($followUp),
        ]);
    }

    private function itemSource(): CatchUpItemSource
    {
        $class = (string) config('gocha.catch_up.item_source', BriefItemSource::class);
        $source = app($class);

        return $source instanceof CatchUpItemSource ? $source : app(BriefItemSource::class);
    }

    /**
     * The overall summary (4-05) when one was written and the reader may see
     * it. Null otherwise; the app then shows `briefing`.
     *
     * @return array{summary: string, generatedAt: string|null, conversationCount: int}|null
     */
    private function overall($user, AiConsent $consent, int $briefCount): ?array
    {
        if ($briefCount === 0 || ! $consent->canShowOutputTo($user, AiConsent::CATCH_UP_OVERVIEW)) {
            return null;
        }

        $overview = CatchUpOverview::query()->where('user_id', $user->id)->first();
        if (! $overview || trim((string) $overview->summary) === '') {
            return null;
        }

        return [
            'summary' => (string) $overview->summary,
            'generatedAt' => $overview->generated_at?->toIso8601String(),
            'conversationCount' => (int) $overview->conversation_count,
        ];
    }

    /**
     * Highest priority first, then the newest message; the rank is internal.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function sortItems(array $items): array
    {
        usort($items, fn (array $left, array $right): int => [$left['rank'], -(int) ($left['messageId'] ?? 0)]
            <=> [$right['rank'], -(int) ($right['messageId'] ?? 0)]);

        return array_map(function (array $item) {
            unset($item['rank']);

            return $item;
        }, $items);
    }

    private function rank(string $priority): int
    {
        return match ($priority) {
            'high' => 0,
            'medium' => 1,
            default => 2,
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $attention
     * @param  array<int, array<string, mixed>>  $conversations
     */
    private function briefingText(array $attention, array $conversations): string
    {
        if ($attention !== []) {
            $texts = array_map(fn (array $item) => $item['text'], array_slice($attention, 0, 3));

            return implode(' ', $texts);
        }

        $high = array_values(array_filter(
            $conversations,
            fn (array $item) => $item['priority'] === 'High',
        ));
        if ($high !== []) {
            return 'You have conversations that need a reply.';
        }

        if ($conversations !== []) {
            return "You're caught up.";
        }

        return '';
    }

    /**
     * @param  array<int, mixed>  $plans
     * @return array<int, string>
     */
    private function formatPlans(array $plans): array
    {
        $out = [];
        foreach ($plans as $plan) {
            if (is_string($plan) && trim($plan) !== '') {
                $out[] = $plan;
                continue;
            }
            if (! is_array($plan)) {
                continue;
            }
            $when = trim((string) ($plan['when'] ?? ''));
            $what = trim((string) ($plan['what'] ?? ''));
            if ($what === '') {
                continue;
            }
            $out[] = $when !== '' ? $when.': '.$what : $what;
        }

        return $out;
    }

    private function displayPriority(string $priority): string
    {
        return match (strtolower($priority)) {
            'high' => 'High',
            'medium' => 'Medium',
            default => 'Low',
        };
    }

    private function avatarLabel(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $initials = '';
        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= strtoupper(substr($part, 0, 1));
        }

        return $initials !== '' ? $initials : 'G';
    }
}
