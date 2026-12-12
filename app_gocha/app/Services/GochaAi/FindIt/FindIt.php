<?php

namespace App\Services\GochaAi\FindIt;

use App\Models\User;
use App\Services\Ai\Pipeline\AiConsent;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Retrieval\RetrievalSearch;

/**
 * Who gets "Find it" (4-08, docs/design/ai-pipeline.md section 16).
 *
 * On only when its own switch (`gocha.gocha_ai.find_it.enabled`), the AI
 * pipeline and retrieval (4-03) are all on. A person uses it when they may
 * use Gocha AI chat and retrieval (consent version 2, AiConsent). With any of
 * it off, Gocha AI chat and search work exactly as shipped.
 */
final class FindIt
{
    public function __construct(private AiConsent $consent)
    {
    }

    public static function enabled(): bool
    {
        return (bool) config('gocha.gocha_ai.find_it.enabled')
            && (bool) config('gocha.ai_pipeline.enabled')
            && RetrievalSearch::enabled();
    }

    public function availableFor(?User $user): bool
    {
        return self::enabled()
            && $this->consent->canTrigger($user, AiConsent::ASSISTANT_CHAT)
            && $this->consent->canTrigger($user, AiFeature::RETRIEVAL_INDEX);
    }
}
