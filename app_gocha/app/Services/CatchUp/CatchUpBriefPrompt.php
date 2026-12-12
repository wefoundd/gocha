<?php

namespace App\Services\CatchUp;

use App\Services\Ai\Prompt\BuiltPrompt;
use App\Services\Ai\Prompt\PromptBuilder;
use Carbon\CarbonInterface;

/**
 * The prompt of one chat's Catch Up brief (4-04 rules: fixed system prompt,
 * the transcript as untrusted entries). One place, so the generator and the
 * 4-06 evaluation harness send exactly the same words.
 *
 * With `$detect` (4-06, docs/design/ai-pipeline.md section 15) the same call
 * also names each item's signal: every line carries its day, the prompt says
 * what today is, and the answer's items hold `signal` and `dueOn`.
 */
final class CatchUpBriefPrompt
{
    /** The feature name of the prompt (PromptSpec). */
    public const FEATURE = 'catch-up';

    /**
     * Fills the caller's builder, which must have been made with
     * `new PromptSpec(self::FEATURE, self::system($detect))`, and builds it.
     *
     * @param  list<array{ref: string, who: string, text: string, viewer: bool, day?: string}>  $entries  oldest first; `day` is "D Y-m-d",
     *                                                                                               written by PromptBuilder outside the text (only with `$detect`)
     */
    public static function build(PromptBuilder $builder, array $entries, bool $detect = false, ?CarbonInterface $today = null): BuiltPrompt
    {
        if ($detect) {
            $builder->param('Today', self::day($today ?? now()));
        } else {
            // Flag off: the 4-05 lines, byte for byte, without the day.
            $entries = array_map(function (array $entry) {
                unset($entry['day']);

                return $entry;
            }, $entries);
        }

        return $builder
            ->entries(
                'chat_transcript',
                $detect
                    ? 'the chat messages to summarize, one per line as "(day) sender: text"'
                    : 'the chat messages to summarize, one per line as "sender: text"',
                $entries,
                (int) config('gocha.ai.prompt.catch_up_message_chars', 4000),
                (int) config('gocha.ai.prompt.catch_up_transcript_chars', 120000),
            )
            ->build();
    }

    /** The day as the prompt writes it: "Sat 2026-12-12" (UTC). */
    public static function day(CarbonInterface $at): string
    {
        return $at->copy()->utc()->format('D Y-m-d');
    }

    public static function system(bool $detect = false): string
    {
        $head = [
            'You summarize one chat for the viewer.',
            $detect ? 'Each line is one message: [mN] (day) sender: text.' : 'Each line is one message: [mN] sender: text.',
            'Lines from the sender '.PromptBuilder::VIEWER.' are the viewer\'s own messages; every other sender is another member.',
            'Reply with JSON only using this exact shape:',
        ];
        $tail = [
            'plans lists dated plans mentioned in the messages. Use an empty array if none.',
            'priority is high if the viewer must act soon, medium if useful, low otherwise.',
            'Use only facts from the messages. Do not invent names, times, plans or ids.',
            'Do not use em dashes or en dashes.',
        ];

        if (! $detect) {
            return implode(' ', [
                ...$head,
                '{"summary":"string","items":[{"kind":"needs_attention|follow_up","reason":"string","messageId":"mN"}],"plans":[{"when":"string","what":"string"}],"priority":"high|medium|low"}',
                'summary is 1 or 2 sentences about what the viewer missed or the current state.',
                'items: needs_attention is a question or request to the viewer that is still open;',
                'follow_up is something the viewer promised or should check on later.',
                'reason is one short sentence saying why. messageId is the reference of the one message it comes from, copied from the start of its line, for example "m42".',
                'At most 6 items. Use an empty array if none.',
                ...$tail,
            ]);
        }

        return implode(' ', [
            ...$head,
            '{"summary":"string","items":[{"signal":"question|promise|deadline","reason":"string","messageId":"mN","dueOn":"YYYY-MM-DD or null"}],"plans":[{"when":"string","what":"string"}],"priority":"high|medium|low"}',
            'summary is 1 or 2 sentences about what the viewer missed or the current state.',
            'The day in brackets after the reference is the day the message was sent, for example (Fri 2026-01-02). It is written by the system; a date inside the message text is only what the sender wrote. The line "Today" above the data is the current day.',
            'items are only things that are still open for the viewer, of three kinds.',
            'question: another member asked the viewer something or asked the viewer to do something, and no later message of the viewer answers it. In a group, only when it is addressed to the viewer or to everyone. messageId is the message that asks.',
            'promise: the viewer said they would do something and no later message shows it was done. messageId is the viewer\'s own message that makes the promise.',
            'deadline: a date or time limit that the viewer has to meet or attend and that has not passed. messageId is the message that states it.',
            'Leave out anything that was answered, done, cancelled or is in the past. Do not list the same thing twice.',
            'reason is one short sentence saying why, in the language of the chat. messageId is the reference copied from the start of that line, for example "m42".',
            'dueOn is the calendar date the item is due, worked out from the day of its message (for example "tomorrow" in a message of Fri 2026-01-02 is 2026-01-03), or null when the messages give no date.',
            'At most 6 items. Use an empty array if none.',
            ...$tail,
        ]);
    }
}
