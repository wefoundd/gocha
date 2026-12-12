<?php

namespace App\Services\GochaAi\Ordering;

use App\Models\User;
use App\Services\Ai\Pipeline\AiConsent;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Who gets AI ordering in Gocha AI chat (4-09, docs/design/ai-pipeline.md
 * section 18), and the hourly draft allowance.
 *
 * On only when its own switch (`gocha.gocha_ai.ordering.enabled`,
 * GOCHA_AI_ORDERING_ENABLED) and the AI pipeline are both on. A person uses
 * it when they may use Gocha AI chat (AiConsent). With either off the tools
 * are not offered and Gocha AI chat answers exactly as before.
 */
final class AiOrdering
{
    public function __construct(private AiConsent $consent)
    {
    }

    public static function enabled(): bool
    {
        return (bool) config('gocha.gocha_ai.ordering.enabled')
            && (bool) config('gocha.ai_pipeline.enabled');
    }

    public function availableFor(?User $user): bool
    {
        return self::enabled() && $this->consent->canTrigger($user, AiConsent::ASSISTANT_CHAT);
    }

    /** Drafts this person may still get this hour. Read outside the tool guard. */
    public function draftsLeftThisHour(User $user): int
    {
        return max(0, RateLimiter::remaining($this->key($user), $this->perHour()));
    }

    /** One draft was shown to the person. */
    public function countDraft(User $user): void
    {
        RateLimiter::hit($this->key($user), 3600);
    }

    public function newTurn(User $user): OrderingTurn
    {
        return new OrderingTurn(
            $this->draftsLeftThisHour($user),
            max(1, (int) config('gocha.gocha_ai.ordering.drafts_per_turn', 1)),
        );
    }

    private function perHour(): int
    {
        return max(1, (int) config('gocha.gocha_ai.ordering.drafts_per_hour', 6));
    }

    private function key(User $user): string
    {
        return 'ai-ordering-drafts:'.$user->id;
    }
}
