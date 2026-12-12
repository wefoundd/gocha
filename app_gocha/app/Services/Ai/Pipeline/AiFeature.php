<?php

namespace App\Services\Ai\Pipeline;

use InvalidArgumentException;

/**
 * The AI features that spend money, and their settings from
 * `gocha.ai_pipeline.features` (docs/design/ai-pipeline.md). A feature that is
 * not configured cannot spend.
 */
final class AiFeature
{
    public const CATCH_UP = 'catch_up';

    /** 4-05: the overall Catch Up summary, written from a reader's per-chat summaries. */
    public const CATCH_UP_OVERVIEW = 'catch_up_overview';

    /** Reserved for 4-03. */
    public const RETRIEVAL_INDEX = 'retrieval_index';

    /** Reserved for 4-06. */
    public const ATTENTION = 'attention';

    /** 4-07: reply options for a chat 4-06 flagged, made when the reader asks (SuggestedReplyService). */
    public const SUGGESTED_REPLIES = 'suggested_replies';

    /** 4-10: automated answers to customers in business chats (BusinessAssistantResponder). */
    public const BUSINESS_ASSISTANT = 'business_assistant';

    /** Reserved for 4-08: the user is waiting for the answer. */
    public const ASSISTANT_CHAT = 'assistant_chat';

    /** Degrade order: the lowest is shed first. */
    public const PRIORITIES = ['low' => 0, 'normal' => 1, 'high' => 2, 'interactive' => 3];

    /** @return list<string> */
    public static function all(): array
    {
        return array_keys((array) config('gocha.ai_pipeline.features', []));
    }

    public static function exists(string $feature): bool
    {
        return is_array(config('gocha.ai_pipeline.features.'.$feature));
    }

    /** @return array<string, mixed> */
    public static function config(string $feature): array
    {
        $config = config('gocha.ai_pipeline.features.'.$feature);
        if (! is_array($config)) {
            throw new InvalidArgumentException('Unknown AI feature: '.$feature);
        }

        return $config;
    }

    public static function priority(string $feature): int
    {
        return self::PRIORITIES[(string) (self::config($feature)['priority'] ?? 'low')] ?? 0;
    }

    public static function tier(string $feature): string
    {
        return (string) (self::config($feature)['tier'] ?? AiModelTiers::CHEAP);
    }

    public static function estimateMicros(string $feature): int
    {
        return max(1, (int) (self::config($feature)['estimate_micros'] ?? 1000));
    }

    public static function dailyMicros(string $feature): int
    {
        return max(0, (int) (self::config($feature)['daily_micros'] ?? 0));
    }

    public static function ceilingPercent(string $feature): int
    {
        return min(100, max(0, (int) (self::config($feature)['ceiling_percent'] ?? 0)));
    }

    public static function maxOutputTokens(string $feature): int
    {
        return max(0, (int) (self::config($feature)['max_output_tokens'] ?? 0));
    }
}
