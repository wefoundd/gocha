<?php

namespace App\Services\Ai\Output;

use App\Services\Ai\Prompt\BuiltPrompt;
use App\Services\Ai\Prompt\UntrustedText;

/**
 * The shared check on everything a model writes before Gocha stores or shows
 * it (4-04, docs/design/ai-prompt-safety.md section 5). A model that read
 * hostile content may have followed it; this is where that stops.
 *
 * - json(): the answer matches the feature's schema exactly, every string
 *   passes its text rules, every reference was in the prompt.
 * - text(): the text rules alone, for free-text answers.
 *
 * A failed check throws AiOutputRejectedException (rule and field, never the
 * content). The caller discards the whole answer and falls back.
 */
final class OutputValidator
{
    /** Schemes and "www." links. */
    private const URL_WITH_SCHEME = '~(?:\b[a-z][a-z0-9+.-]{1,15}://|\bwww\.)[^\s<>"\'\]\)]+|\b(?:javascript|vbscript|mailto|intent)\s*:\S+|\bdata:[a-z]+/\S+~iu';

    /**
     * Bare domains: "name.tld/path", or "name.tld" with a common ending. The
     * endings that are also words count in lower case only, so a sentence
     * with a missing space ("the shop.Online orders") is not a link.
     */
    private const URL_BARE = '~\b(?:[A-Za-z0-9-]+\.)+(?:[A-Za-z]{2,24}/[^\s<>"\'\]\)]*|(?:(?i:com|net|org|io|ai|co|ly|xyz|biz|gg|tv|ru|cn|uk)|app|info|dev|link|site|online|shop|store|page|click|top)\b(?![.-]?[A-Za-z0-9]))~u';

    private const HTML_TAG = '~</?[a-zA-Z!?][^<>]*>|<!--|&#x?[0-9a-f]{1,7};~i';

    /**
     * Characters the product never shows in AI text (`gocha.ai.forbidden_characters`).
     *
     * @return list<string>
     */
    public static function forbiddenCharacters(): array
    {
        return array_values(array_filter(
            (array) config('gocha.ai.forbidden_characters', ["\u{2014}", "\u{2013}"]),
            fn ($char) => is_string($char) && $char !== '',
        ));
    }

    /**
     * @param  array<string, mixed>  $output  the decoded answer
     * @param  BuiltPrompt|null  $prompt  the prompt it answers; needed for references and FROM_INPUT links
     * @return array<string, mixed> the answer with its strings cleaned
     *
     * @throws AiOutputRejectedException
     */
    public function json(array $output, OutputSpec $spec, ?BuiltPrompt $prompt = null): array
    {
        if (! JsonSchema::conforms($output, $spec->schema)) {
            throw new AiOutputRejectedException(AiOutputRejectedException::SCHEMA);
        }

        /** @var array<string, mixed> $clean */
        $clean = $this->walk($output, '', $spec, $prompt);

        return $clean;
    }

    /**
     * @param  string  $input  the prompt's data (BuiltPrompt::$dataText), for FROM_INPUT links
     *
     * @throws AiOutputRejectedException
     */
    public function text(string $value, TextRules $rules, string $input = '', string $path = ''): string
    {
        // Hidden and control characters never reach storage or the screen.
        $value = UntrustedText::withoutHidden($value);

        if ($rules->html === TextRules::REJECT && preg_match(self::HTML_TAG, $value) === 1) {
            throw new AiOutputRejectedException(AiOutputRejectedException::HTML, $path);
        }
        if ($rules->html === TextRules::NEUTRALISE) {
            $value = preg_replace(self::HTML_TAG, ' ', $value) ?? '';
        }

        if ($rules->urls !== TextRules::ALLOW) {
            $value = $this->applyUrlRule($value, $rules, $input, $path);
        }

        $forbidden = self::forbiddenCharacters();
        if ($rules->forbidden === TextRules::REJECT && $forbidden !== [] && str_replace($forbidden, '', $value) !== $value) {
            throw new AiOutputRejectedException(AiOutputRejectedException::FORBIDDEN_CHARACTERS, $path);
        }
        if ($rules->forbidden === TextRules::NEUTRALISE) {
            $value = str_replace($forbidden, $rules->forbiddenReplacement, $value);
        }

        $value = $rules->singleLine
            ? trim(preg_replace('/\s+/u', ' ', $value) ?? '')
            : trim($value);

        $tooLong = mb_strlen($value, 'UTF-8') > $rules->maxChars
            || ($rules->maxBytes !== null && strlen($value) > $rules->maxBytes);
        if ($tooLong && ! $rules->cutWhenTooLong) {
            throw new AiOutputRejectedException(AiOutputRejectedException::TOO_LONG, $path);
        }
        if ($tooLong) {
            $value = mb_substr($value, 0, $rules->maxChars, 'UTF-8');
            if ($rules->maxBytes !== null) {
                // Never cuts a character in half.
                $value = mb_strcut($value, 0, $rules->maxBytes, 'UTF-8');
            }
            $value = rtrim($value);
        }

        if ($value === '' && ! $rules->allowEmpty) {
            throw new AiOutputRejectedException(AiOutputRejectedException::EMPTY, $path);
        }

        return $value;
    }

    /**
     * Whether text holds something a client could turn into a link.
     */
    public static function containsUrl(string $value): bool
    {
        return preg_match(self::URL_WITH_SCHEME, $value) === 1 || preg_match(self::URL_BARE, $value) === 1;
    }

    private function applyUrlRule(string $value, TextRules $rules, string $input, string $path): string
    {
        $input = mb_strtolower($input, 'UTF-8');
        $handle = function (array $match) use ($rules, $input, $path): string {
            $url = $match[0];
            if ($rules->urls === TextRules::FROM_INPUT) {
                $bare = mb_strtolower(rtrim($url, ".,;:!?)]}'\"\u{3002}"), 'UTF-8');
                if ($bare !== '' && str_contains($input, $bare)) {
                    return $url;
                }
            }
            if ($rules->urls === TextRules::NEUTRALISE) {
                return '[link]';
            }

            throw new AiOutputRejectedException(AiOutputRejectedException::URL, $path);
        };

        $value = preg_replace_callback(self::URL_WITH_SCHEME, $handle, $value) ?? '';

        return preg_replace_callback(self::URL_BARE, $handle, $value) ?? '';
    }

    private function walk(mixed $value, string $path, OutputSpec $spec, ?BuiltPrompt $prompt): mixed
    {
        if (in_array($path, $spec->references, true)) {
            // null is "no reference" where the schema allows it.
            if ($value === null) {
                return null;
            }
            $reference = is_int($value) ? (string) $value : $value;
            if (! is_string($reference) || $prompt === null || ! $prompt->hasReference($reference)) {
                throw new AiOutputRejectedException(AiOutputRejectedException::UNKNOWN_REFERENCE, $path);
            }

            return $reference;
        }

        if (is_string($value)) {
            return $this->text($value, $spec->fields[$path] ?? $spec->text, $prompt?->dataText ?? '', $path);
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $child) {
                $segment = is_int($key) ? '*' : (string) $key;
                $out[$key] = $this->walk($child, $path === '' ? $segment : $path.'.'.$segment, $spec, $prompt);
            }

            return $out;
        }

        return $value;
    }
}
