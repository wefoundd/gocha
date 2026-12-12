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
     * @param  list<string>  $toolReferences  refs a tool of this turn returned to the model (4-08,
     *                                        ToolTranscript::references()); accepted next to the prompt's own
     * @return array<string, mixed> the answer with its strings cleaned
     *
     * @throws AiOutputRejectedException
     */
    public function json(array $output, OutputSpec $spec, ?BuiltPrompt $prompt = null, array $toolReferences = []): array
    {
        if (! JsonSchema::conforms($output, $spec->schema)) {
            throw new AiOutputRejectedException(AiOutputRejectedException::SCHEMA);
        }

        /** @var array<string, mixed> $clean */
        $clean = $this->walk($output, '', $spec, $prompt, array_fill_keys(array_values(array_filter($toolReferences, 'is_string')), true));

        return $clean;
    }

    /**
     * @param  string  $input  the prompt's data (BuiltPrompt::$dataText), for FROM_INPUT links
     *                          (the links in it are extracted with the same LinkFinder and compared)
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
     * Whether text holds something a client could turn into a link (LinkFinder).
     */
    public static function containsUrl(string $value): bool
    {
        return LinkFinder::has(LinkFinder::normalise($value));
    }

    private function applyUrlRule(string $value, TextRules $rules, string $input, string $path): string
    {
        $normalised = LinkFinder::normalise($value);

        if ($rules->urls === TextRules::FROM_INPUT) {
            // Links are compared, not searched for as text: each link of the answer must
            // be one the prompt's data had, after both are normalised (LinkFinder::key).
            $links = LinkFinder::find($normalised);
            if ($links === []) {
                return $value;
            }
            $allowed = [];
            foreach (LinkFinder::find(LinkFinder::normalise($input), true) as $link) {
                $allowed[LinkFinder::key($link)] = true;
            }
            foreach ($links as $link) {
                $key = LinkFinder::key($link);
                if ($key === '' || ! isset($allowed[$key])) {
                    throw new AiOutputRejectedException(AiOutputRejectedException::URL, $path);
                }
            }

            return $value;
        }

        if ($rules->urls === TextRules::NEUTRALISE) {
            $link = fn (): string => '[link]';
            if ($normalised === $value) {
                return LinkFinder::replace($value, $link);
            }
            // Look-alike letters (full-width, ligatures): the link is only visible in the
            // normalised text, so that is the text that is kept.
            $replaced = LinkFinder::replace($value, $link);
            $again = LinkFinder::normalise($replaced);

            return LinkFinder::has($again) ? LinkFinder::replace($again, $link) : $replaced;
        }

        if (LinkFinder::has($normalised)) {
            throw new AiOutputRejectedException(AiOutputRejectedException::URL, $path);
        }

        return $value;
    }

    /**
     * @param  array<string, true>  $toolReferences
     */
    private function walk(mixed $value, string $path, OutputSpec $spec, ?BuiltPrompt $prompt, array $toolReferences = []): mixed
    {
        if (in_array($path, $spec->references, true)) {
            // null is "no reference" where the schema allows it.
            if ($value === null) {
                return null;
            }
            $reference = is_int($value) ? (string) $value : $value;
            if (! is_string($reference) || (! isset($toolReferences[$reference]) && ($prompt === null || ! $prompt->hasReference($reference)))) {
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
                $out[$key] = $this->walk($child, $path === '' ? $segment : $path.'.'.$segment, $spec, $prompt, $toolReferences);
            }

            return $out;
        }

        return $value;
    }
}
