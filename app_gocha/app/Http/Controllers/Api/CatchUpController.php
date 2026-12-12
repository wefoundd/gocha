<?php

namespace App\Http\Controllers\Api;

use App\Services\Ai\Pipeline\AiConsent;
use App\Http\Controllers\Controller;
use App\Models\CatchUpBrief;
use App\Models\Conversation;
use App\Services\CatchUp\CatchUpOverviewGenerator;
use App\Services\CatchUp\Items\AttentionItemSource;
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
 *
 * 4-06 adds to each item, only while `gocha.attention.enabled` and the
 * pipeline flag are on and the reader holds consent version 2
 * (AttentionItemSource::activeFor): `signal` (question|promise|deadline|null), `dueOn`
 * (Y-m-d|null) and `dismissKey` (what POST /api/catch-up/dismissals takes;
 * null when the item has no message). Resolved and dismissed items are left
 * out by the item source (AttentionItemSource).
 *
 * Only briefs of chats the reader may open are read (a participant row, and
 * a broadcast list only for its owner: Conversation::scopeListedFor). The
 * shipped `attention` list holds only "needs attention" items, as older
 * builds label it (PR #118 review).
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

        $briefs = self::briefsOf($user);
        // 4-06 fields are only sent while detection is on for this reader: the switch,
        // the pipeline flag and consent version 2 (a reader below it gets the 4-05 response).
        $attentionOn = app(AttentionItemSource::class)->activeFor($user);

        $items = app(CatchUpItemVisibility::class)->filter(
            $user,
            app(CatchUpItemSource::class)->itemsFor($user, $briefs),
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
                if ($attentionOn) {
                    $row['signal'] = $item->signal;
                    $row['dueOn'] = $item->dueOn;
                    $row['dismissKey'] = $item->dismissKey();
                }
                if ($item->kind === CatchUpItem::FOLLOW_UP) {
                    $followUp[] = $row;

                    continue;
                }
                $needsAttention[] = $row;

                // Shipped list, which older builds title "Needs attention": only those
                // items, still only shown when visible now. Never a follow-up.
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

        $overall = $this->overall($user, $consent);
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

    /**
     * The reader's briefs of the chats they may open (a broadcast list is its
     * owner's alone), conversations loaded.
     *
     * @return \Illuminate\Support\Collection<int, CatchUpBrief>
     */
    public static function briefsOf($user)
    {
        return CatchUpBrief::query()
            ->where('user_id', $user->id)
            ->whereIn('conversation_id', Conversation::query()->listedFor($user)->select('conversations.id'))
            ->with(['conversation.participants', 'conversation.participantRows'])
            ->get()
            ->filter(fn (CatchUpBrief $brief) => $brief->conversation !== null)
            ->values();
    }

    /**
     * The overall summary (4-05) when the reader may see it and it is still
     * current (CatchUpOverviewGenerator::current: flag and kill switch on,
     * written from exactly the briefs the reader gets now, every message of
     * them still visible). Null otherwise; the app then shows `briefing`.
     *
     * @return array{summary: string, generatedAt: string|null, conversationCount: int}|null
     */
    private function overall($user, AiConsent $consent): ?array
    {
        if (! $consent->canShowOutputTo($user, AiConsent::CATCH_UP_OVERVIEW)) {
            return null;
        }

        $overview = app(CatchUpOverviewGenerator::class)->current($user);
        if (! $overview) {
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
