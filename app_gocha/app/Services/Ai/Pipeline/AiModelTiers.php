<?php

namespace App\Services\Ai\Pipeline;

/**
 * Model per tier and the price of a call, both from config
 * (`gocha.ai_pipeline.tiers`, `.prices`). Integer arithmetic only: prices are
 * micro-dollars per 1000 tokens and every part is rounded up.
 */
final class AiModelTiers
{
    public const CHEAP = 'cheap';

    public const STANDARD = 'standard';

    public const PREMIUM = 'premium';

    /** An unknown or empty tier falls back to the cheap one. */
    public static function model(string $tier): string
    {
        $model = config('gocha.ai_pipeline.tiers.'.$tier);
        if (! is_string($model) || trim($model) === '') {
            $model = config('gocha.ai_pipeline.tiers.'.self::CHEAP);
        }
        if (! is_string($model) || trim($model) === '') {
            $model = (string) config('gocha.openai.model', 'gpt-4o-mini');
        }

        return trim($model);
    }

    public static function normalize(string $tier): string
    {
        return in_array($tier, [self::CHEAP, self::STANDARD, self::PREMIUM], true) ? $tier : self::CHEAP;
    }

    public static function costMicros(string $model, int $inputTokens, int $outputTokens): int
    {
        $price = config('gocha.ai_pipeline.prices', [])[$model] ?? null;
        if (! is_array($price) || count($price) < 2) {
            $price = (array) config('gocha.ai_pipeline.default_price', [5_000, 15_000]);
        }
        [$in, $out] = array_map('intval', array_values($price));

        return intdiv(max(0, $inputTokens) * $in + 999, 1000)
            + intdiv(max(0, $outputTokens) * $out + 999, 1000);
    }
}
