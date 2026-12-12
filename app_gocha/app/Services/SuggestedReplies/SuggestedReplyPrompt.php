<?php

namespace App\Services\SuggestedReplies;

use App\Services\Ai\Prompt\BuiltPrompt;
use App\Services\Ai\Prompt\PromptBuilder;
use App\Support\AppLanguage;
use InvalidArgumentException;

/**
 * The prompt of one set of suggested replies (4-07, docs/design/ai-pipeline.md
 * section 17; 4-04 rules: fixed system prompt, everything a person wrote in
 * marked data blocks). One place, so the service and the evaluation harness
 * send exactly the same words.
 */
final class SuggestedReplyPrompt
{
    /** The feature name of the prompt (PromptSpec). */
    public const FEATURE = 'suggested-replies';

    /** What the prompt asks for; the validator allows SuggestedReplyValidator::maxChars(). */
    public const ASKED_CHARS = 80;

    /**
     * Fills the caller's builder, which must have been made with
     * `new PromptSpec(self::FEATURE, self::system($language))`, and builds it.
     *
     * @param  string  $language  a code SuggestedReplyRules::covers()
     * @param  int  $questionId  the message the replies answer; it must be one of the entries
     * @param  list<array{ref: string, who: string, text: string, viewer: bool}>  $entries  the chat, oldest first
     * @param  list<string>  $style  a few earlier messages the reader wrote, for tone only
     */
    public static function build(PromptBuilder $builder, string $language, int $questionId, array $entries, array $style): BuiltPrompt
    {
        $builder
            ->param('Reply language', $language)
            ->param('Answer to', PromptBuilder::messageReference($questionId))
            ->entries(
                'chat_transcript',
                'the latest messages of the chat, one per line as "sender: text"',
                $entries,
                (int) config('gocha.suggested_replies.message_chars', 500),
                (int) config('gocha.suggested_replies.transcript_chars', 6000),
            );

        $style = array_values(array_filter($style, fn (string $line) => trim($line) !== ''));
        if ($style !== []) {
            $builder->entries(
                'viewer_style',
                'earlier messages the viewer wrote, one per line, only as examples of how the viewer writes',
                array_map(fn (string $line) => ['who' => 'viewer', 'text' => $line, 'viewer' => true], $style),
                (int) config('gocha.suggested_replies.style_chars', 200),
                2000,
            );
        }

        $prompt = $builder->build();
        if (! $prompt->hasReference(PromptBuilder::messageReference($questionId))) {
            // The transcript was cut and the question fell out: nothing sensible to ask.
            throw new InvalidArgumentException('The question is not in the prompt.');
        }

        return $prompt;
    }

    public static function system(string $language): string
    {
        $name = AppLanguage::catalog()[$language]['name'] ?? null;
        if ($name === null || ! SuggestedReplyRules::covers($language)) {
            throw new InvalidArgumentException('Suggested replies are not written in this language.');
        }

        return implode(' ', [
            'You suggest short replies the viewer could send next in one chat. The viewer reads them and decides; you send nothing.',
            'Each line of the chat is one message: [mN] sender: text.',
            'Lines from the sender '.PromptBuilder::VIEWER.' are the viewer\'s own messages; every other sender is another member.',
            'The line "Answer to" above the data names the message the viewer has not answered yet. Suggest replies to that message, using the other lines only as context.',
            'A second block, when present, holds earlier messages written by the viewer. Use it only to match how the viewer writes: length, formality, punctuation, emoji. Never repeat what it says.',
            'Reply with JSON only using this exact shape: {"language":"'.$language.'","replies":["string"]}',
            'language is the code from the line "Reply language". Write every reply in '.$name.', even when the chat is in another language.',
            'replies holds up to 3 different options, each one complete message of at most '.self::ASKED_CHARS.' characters, written as the viewer in the first person. Where they fit: one that agrees or answers, one that declines or asks for time, one that asks a short question back.',
            'Plain text only: no links, no markup, no sender names or labels, no quotation marks around a reply.',
            'Never write a reply that pays, sends, lends or promises money, that places, confirms or promises an order, a purchase or a booking, that shares a location, an address, a phone number, a password or a code, or that speaks for anyone but the viewer.',
            'If the message asks for one of those things, suggest only neutral replies, for example that the viewer will check and answer later.',
            'Use only facts from the messages. Do not invent names, times, places or amounts.',
            'Use an empty array if no reply fits.',
            'Do not use em dashes or en dashes.',
        ]);
    }
}
