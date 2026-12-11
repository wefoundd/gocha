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

    /** Not a chat tier: the ledger name of embeddings calls (4-03). Never chosen by normalize(). */
    public const EMBEDDING = 'embedding';

    public static function embeddingModel(): string
    {
        $model = config('gocha.ai_retrieval.embedding_model');

        return is_string($model) && trim($model) !== '' ? trim($model) : 'text-embedding-3-small';
    }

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

    /** Used when neither the model's price nor default_price is valid. */
    private const FALLBACK_PRICE = [5_000, 15_000];

    public static function costMicros(string $model, int $inputTokens, int $outputTokens): int
    {
        [$in, $out] = self::price($model);

        return intdiv(max(0, $inputTokens) * $in + 999, 1000)
            + intdiv(max(0, $outputTokens) * $out + 999, 1000);
    }

    /**
     * [input, output] micro-dollars per 1000 tokens. A price that is missing
     * or not two whole numbers of zero or more is not trusted: the model is
     * then charged at default_price (high on purpose), and a bad default_price
     * falls back to FALLBACK_PRICE. So a typo in the table can make a call
     * look dearer, never cheaper or negative.
     *
     * @return array{0: int, 1: int}
     */
    public static function price(string $model): array
    {
        $prices = config('gocha.ai_pipeline.prices', []);

        return self::validPrice(is_array($prices) ? ($prices[$model] ?? null) : null)
            ?? self::validPrice(config('gocha.ai_pipeline.default_price'))
            ?? self::FALLBACK_PRICE;
    }

    /** @return array{0: int, 1: int}|null */
    private static function validPrice(mixed $price): ?array
    {
        if (! is_array($price) || count($price) !== 2) {
            return null;
        }

        $parts = [];
        foreach (array_values($price) as $part) {
            if (is_int($part) || (is_string($part) && ctype_digit($part))) {
                $parts[] = (int) $part;
            } elseif (is_float($part) && is_finite($part) && $part >= 0 && floor($part) === $part) {
                $parts[] = (int) $part;
            } else {
                return null;
            }
        }
        if ($parts[0] < 0 || $parts[1] < 0) {
            return null;
        }

        return [$parts[0], $parts[1]];
    }
}
