<?php

namespace App\Services\SuggestedReplies;

use App\Services\Ai\Output\AiOutputRejectedException;
use App\Services\Ai\Output\JsonSchema;
use App\Services\Ai\Output\OutputValidator;
use App\Services\Ai\Output\TextRules;

/**
 * Checks a suggested-replies answer (4-07) before anything is stored or
 * shown. The whole answer is refused when its shape or its language tag is
 * wrong; otherwise each option is checked on its own and a bad one is
 * dropped, so one bad option does not cost the reader the good ones.
 *
 * An option is dropped when it: is empty or longer than the cap; holds a
 * link, HTML or a forbidden character (the shared 4-04 rules); is mostly in
 * another script than the language asked for; starts like a line of the
 * transcript (a sender label or a message reference: it would read as
 * someone else speaking); would pay, order or share private data
 * (SuggestedReplyRules); or repeats an earlier option.
 */
class SuggestedReplyValidator
{
    public const MAX_OPTIONS = 3;

    /** More than this many strings in the answer is not the shape that was asked for. */
    private const MAX_ANSWERED = 6;

    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'language' => ['type' => 'string', 'maxLength' => 12],
            'replies' => ['type' => 'array', 'maxItems' => self::MAX_ANSWERED, 'items' => ['type' => 'string']],
        ],
        'required' => ['language', 'replies'],
        'additionalProperties' => false,
    ];

    public function __construct(private OutputValidator $output)
    {
    }

    public static function maxChars(): int
    {
        return max(20, (int) config('gocha.suggested_replies.max_chars', 120));
    }

    /**
     * @param  array<string, mixed>  $decoded  the model's answer
     * @param  string  $language  the language that was asked for
     * @param  list<string>  $senders  the sender names the prompt showed
     * @param  array<string, int>  $dropped  filled with rule => how many options it dropped
     * @return list<string> at most MAX_OPTIONS options, as they may be shown
     *
     * @throws AiOutputRejectedException when the whole answer is unusable
     */
    public function validate(array $decoded, string $language, array $senders = [], array &$dropped = []): array
    {
        if (! JsonSchema::conforms($decoded, self::SCHEMA)) {
            throw new AiOutputRejectedException(AiOutputRejectedException::SCHEMA);
        }
        if (strtolower(trim($decoded['language'])) !== $language) {
            // Written for another language than the reader's: none of it is shown.
            throw new AiOutputRejectedException(AiOutputRejectedException::SCHEMA, 'language');
        }

        $rules = new TextRules(maxChars: self::maxChars(), singleLine: true, allowEmpty: false);
        $kept = [];
        $seen = [];
        foreach ($decoded['replies'] as $index => $option) {
            try {
                $text = $this->output->text($option, $rules, '', 'replies.'.$index);
            } catch (AiOutputRejectedException $e) {
                $dropped[$e->reason] = ($dropped[$e->reason] ?? 0) + 1;

                continue;
            }

            $reason = match (true) {
                ! SuggestedReplyRules::matchesScript($text, $language) => 'language',
                self::looksLikeTranscriptLine($text, $senders) => 'speaker',
                SuggestedReplyRules::riskyIntent($text) !== null => (string) SuggestedReplyRules::riskyIntent($text),
                isset($seen[SuggestedReplyRules::fold($text)]) => 'duplicate',
                default => null,
            };
            if ($reason !== null) {
                $dropped[$reason] = ($dropped[$reason] ?? 0) + 1;

                continue;
            }

            $seen[SuggestedReplyRules::fold($text)] = true;
            if (count($kept) >= self::MAX_OPTIONS) {
                // A fourth good one: never more than three are shown.
                $dropped['extra'] = ($dropped['extra'] ?? 0) + 1;

                continue;
            }
            $kept[] = $text;
        }

        return $kept;
    }

    /**
     * "Bob: sure", "You: sure", "[m12] sure" or a data marker: the shape of a
     * transcript line, which in the chat would read as another person's words.
     *
     * @param  list<string>  $senders
     */
    private static function looksLikeTranscriptLine(string $text, array $senders): bool
    {
        if (preg_match('/^\s*\[?m\d+\]/iu', $text) === 1 || str_contains($text, '<<') || str_contains($text, '>>')) {
            return true;
        }

        $start = SuggestedReplyRules::fold($text);
        foreach ([...$senders, 'You', 'Viewer', 'Member', 'Assistant', 'System'] as $sender) {
            $label = SuggestedReplyRules::fold(trim($sender));
            if ($label !== '' && preg_match('/^\s*"?'.preg_quote($label, '/').'"?\s*[:\x{FF1A}]/u', $start) === 1) {
                return true;
            }
        }

        return false;
    }
}
