<?php

namespace App\Services\CatchUp;

use App\Services\Ai\Output\AiOutputRejectedException;
use App\Services\Ai\Output\OutputSpec;
use App\Services\Ai\Output\OutputValidator;
use App\Services\Ai\Output\TextRules;
use App\Services\Ai\Prompt\BuiltPrompt;
use App\Services\Ai\Prompt\PromptBuilder;
use App\Services\CatchUp\Attention\AttentionContext;
use App\Services\CatchUp\Attention\AttentionResolution;
use App\Services\CatchUp\Attention\AttentionSignal;
use InvalidArgumentException;

class CatchUpBriefValidator
{
    /** 4-05 item kinds. 4-06 detection uses the same two. */
    public const NEEDS_ATTENTION = 'needs_attention';

    public const FOLLOW_UP = 'follow_up';

    public const KINDS = [self::NEEDS_ATTENTION, self::FOLLOW_UP];

    /** More raw items than this is not a brief, it is a broken answer. */
    private const MAX_RAW_ITEMS = 20;

    /**
     * Checks a model answer for one chat. Structural problems (unknown or
     * missing fields, wrong types) reject the whole answer. An item whose
     * `messageId` was not in this chat's prompt is dropped: the model may only
     * point at messages it was shown (4-05), never at an id it made up or read
     * inside a message. The check is the shared one (OutputValidator with the
     * prompt's references, 4-04); without a prompt no item is kept.
     *
     * `items` (4-05) and `attention` (shipped) are both optional. When the
     * answer has `items`, its own `attention` is ignored (those strings were
     * never checked against the prompt) and the stored `attention` is the
     * reasons of the `needs_attention` items only: older app builds show that
     * list as "Needs attention", and a follow-up is not one (PR #118 review).
     * An answer in the shipped shape (no `items` key) returns `items` null, so
     * the brief is read like one written before 4-05: its `attention` strings
     * (under the text rules) are shown without a message to jump to.
     *
     * 4-06 (`$context` given, detection on): an item may also carry `signal`
     * (question, promise, deadline) and `dueOn`. The kind then follows from the
     * signal. Checked against our own rows, not the model's word: a question
     * must cite a message of someone else and a promise one of the reader's
     * own, otherwise the item is dropped; the signal is taken off (the item
     * stays a plain 4-05 one) when the cited message's sender does not allow
     * the `attention` feature; `dueOn` must be a real date near its message.
     * Without `$context` those two fields are unknown fields: rejected.
     *
     * @param  array<string, mixed>  $payload
     * @param  BuiltPrompt|null  $prompt  this chat's prompt; its message references (4-04) are the only ids an item may cite
     * @return array{summary: string, attention: array<int, string>, plans: array<int, array{when: string, what: string}>, priority: string, items: array<int, array{kind: string, reason: string, messageId: int, signal?: string, dueOn?: string}>|null}
     */
    public function validate(array $payload, ?BuiltPrompt $prompt = null, ?AttentionContext $context = null): array
    {
        $allowed = ['summary', 'attention', 'plans', 'priority', 'items'];
        $unknown = array_diff(array_keys($payload), $allowed);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Catch Up payload has unknown fields.');
        }

        foreach (['summary', 'plans', 'priority'] as $key) {
            if (! array_key_exists($key, $payload)) {
                throw new InvalidArgumentException('Catch Up payload is missing '.$key.'.');
            }
        }
        if (! array_key_exists('attention', $payload) && ! array_key_exists('items', $payload)) {
            throw new InvalidArgumentException('Catch Up payload is missing items.');
        }

        if (! is_string($payload['summary'])) {
            throw new InvalidArgumentException('Catch Up summary must be a string.');
        }

        $summary = $this->cleanText($payload['summary'], 2000);
        if ($summary === '') {
            throw new InvalidArgumentException('Catch Up summary is empty.');
        }

        // The shipped shape (no `items`): its strings, under the text rules. With
        // `items`, the answer's `attention` is not read at all (see below).
        $attention = [];
        if (! array_key_exists('items', $payload)) {
            if (! is_array($payload['attention']) || count($payload['attention']) > 8) {
                throw new InvalidArgumentException('Catch Up attention must be an array of up to 8 items.');
            }

            foreach ($payload['attention'] as $item) {
                if (! is_string($item)) {
                    throw new InvalidArgumentException('Catch Up attention items must be strings.');
                }
                $text = $this->cleanText($item, 400);
                if ($text !== '') {
                    $attention[] = $text;
                }
            }
        }

        if (! is_array($payload['plans']) || count($payload['plans']) > 8) {
            throw new InvalidArgumentException('Catch Up plans must be an array of up to 8 items.');
        }

        $plans = [];
        foreach ($payload['plans'] as $plan) {
            if (! is_array($plan)) {
                throw new InvalidArgumentException('Catch Up plans must be objects.');
            }
            $planUnknown = array_diff(array_keys($plan), ['when', 'what']);
            if ($planUnknown !== []) {
                throw new InvalidArgumentException('Catch Up plan has unknown fields.');
            }
            if (! isset($plan['when'], $plan['what']) || ! is_string($plan['when']) || ! is_string($plan['what'])) {
                throw new InvalidArgumentException('Catch Up plan must include when and what strings.');
            }
            $when = $this->cleanText($plan['when'], 80);
            $what = $this->cleanText($plan['what'], 240);
            if ($what === '') {
                continue;
            }
            $plans[] = [
                'when' => $when,
                'what' => $what,
            ];
        }

        if (! is_string($payload['priority'])) {
            throw new InvalidArgumentException('Catch Up priority must be a string.');
        }

        $priority = strtolower(trim($payload['priority']));
        if (! in_array($priority, ['high', 'medium', 'low'], true)) {
            throw new InvalidArgumentException('Catch Up priority must be high, medium, or low.');
        }

        $items = $this->items($payload['items'] ?? [], $prompt, $context);
        if (array_key_exists('items', $payload)) {
            // Older app builds read `attention` as "Needs attention": only those items.
            $attention = array_map(
                fn (array $item) => $item['reason'],
                array_filter($items, fn (array $item) => $item['kind'] === self::NEEDS_ATTENTION),
            );
        }

        return [
            'summary' => $summary,
            'attention' => array_values($attention),
            'plans' => array_values($plans),
            'priority' => $priority,
            'items' => array_key_exists('items', $payload) ? $items : null,
        ];
    }

    /**
     * The overall summary across a reader's chats (4-05): `{"summary": "..."}` only.
     *
     * @param  array<string, mixed>  $payload
     * @return array{summary: string}
     */
    public function validateOverview(array $payload): array
    {
        if (array_keys($payload) !== ['summary'] || ! is_string($payload['summary'])) {
            throw new InvalidArgumentException('Catch Up overview must be {"summary": string}.');
        }

        $summary = $this->cleanText($payload['summary'], 1200);
        if ($summary === '') {
            throw new InvalidArgumentException('Catch Up overview is empty.');
        }

        return ['summary' => $summary];
    }

    /**
     * @param  mixed  $raw
     * @return array<int, array{kind: string, reason: string, messageId: int, signal?: string, dueOn?: string}>
     */
    private function items($raw, ?BuiltPrompt $prompt, ?AttentionContext $context): array
    {
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) > self::MAX_RAW_ITEMS) {
            throw new InvalidArgumentException('Catch Up items must be a list of up to '.self::MAX_RAW_ITEMS.' objects.');
        }

        $max = max(0, (int) config('gocha.catch_up.max_items_per_conversation', 6));
        $output = new OutputValidator();
        $spec = $this->itemSpec();
        $items = [];
        $seen = [];

        foreach ($raw as $item) {
            $fields = $context !== null ? ['kind', 'signal', 'reason', 'messageId', 'dueOn'] : ['kind', 'reason', 'messageId'];
            if (! is_array($item) || array_diff(array_keys($item), $fields) !== []) {
                throw new InvalidArgumentException('Catch Up items must be objects with kind, reason and messageId.');
            }

            $kind = is_string($item['kind'] ?? null) ? strtolower(trim($item['kind'])) : '';
            // 4-06: the signal decides the kind. Only read when detection is on.
            $signal = $context !== null && is_string($item['signal'] ?? null) ? strtolower(trim($item['signal'])) : null;
            $signal = AttentionSignal::isSignal($signal) ? $signal : null;
            if ($signal !== null) {
                $kind = AttentionSignal::kindFor($signal);
            }
            if (! in_array($kind, self::KINDS, true) || ! is_string($item['reason'] ?? null) || $prompt === null) {
                continue;
            }

            // The shared check (4-04): the reference must be one this chat's prompt showed
            // (BuiltPrompt::$references), and the reason passes the brief's text rules. An item
            // that fails is dropped, not fatal: one bad pointer does not cost the whole brief.
            try {
                $checked = $output->json([
                    'kind' => $kind,
                    'reason' => $item['reason'],
                    'messageId' => self::reference($item['messageId'] ?? null),
                ], $spec, $prompt);
            } catch (AiOutputRejectedException) {
                continue;
            }

            $messageId = $prompt->messageId($checked['messageId']);
            $reason = (string) $checked['reason'];
            if ($messageId === null || $reason === '') {
                continue;
            }

            $dueOn = null;
            if ($signal !== null) {
                $facts = $context->messages[$messageId] ?? null;
                // A question comes from someone else, a promise from the reader: our rows decide.
                if ($facts === null
                    || ($signal === AttentionSignal::QUESTION && $facts['viewer'])
                    || ($signal === AttentionSignal::PROMISE && ! $facts['viewer'])) {
                    continue;
                }
                if (! $facts['allowed']) {
                    // Its sender did not agree to the attention feature: a plain 4-05 item.
                    $signal = null;
                } elseif ($signal !== AttentionSignal::QUESTION) {
                    $dueOn = self::dueOn($item['dueOn'] ?? null, $facts['day']);
                }
            }

            $key = ($signal ?? $kind).':'.$messageId;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $items[] = ['kind' => $kind, 'reason' => $reason, 'messageId' => $messageId]
                + ($signal !== null ? ['signal' => $signal] : [])
                + ($dueOn !== null ? ['dueOn' => $dueOn] : []);
            if (count($items) >= $max) {
                break;
            }
        }

        return $items;
    }

    /**
     * The date an item is due, when the model gave a real one that lies near
     * its message: from the day before the message to `max_due_days_ahead`
     * after it. Anything else is no date (the item is kept).
     */
    private static function dueOn(mixed $value, string $messageDay): ?string
    {
        $due = AttentionResolution::day($value);
        $sent = AttentionResolution::day($messageDay);
        if ($due === null || $sent === null) {
            return null;
        }

        $ahead = max(1, (int) config('gocha.attention.max_due_days_ahead', 366));
        if ($due->lt($sent->copy()->subDay()) || $due->gt($sent->copy()->addDays($ahead))) {
            return null;
        }

        return $due->format('Y-m-d');
    }

    private function itemSpec(): OutputSpec
    {
        return new OutputSpec(
            schema: [
                'type' => 'object',
                'properties' => [
                    'kind' => ['type' => 'string', 'enum' => self::KINDS],
                    'reason' => ['type' => 'string'],
                    'messageId' => ['type' => ['string', 'null']],
                ],
                'required' => ['kind', 'reason', 'messageId'],
            ],
            text: $this->textRules(240),
            references: ['messageId'],
        );
    }

    /**
     * The reference as the prompt wrote it ("m12"). A model that drops the
     * letter or adds spaces ("12", " M12 ") is read the same way; the result
     * must still be one of the prompt's own references.
     */
    private static function reference(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (! is_string($value) || preg_match('/^\s*'.PromptBuilder::MESSAGE_REFERENCE.'?(\d{1,18})\s*$/i', $value, $match) !== 1) {
            return null;
        }

        return PromptBuilder::messageReference((int) $match[1]);
    }

    /**
     * The shared output rules (4-04, docs/design/ai-prompt-safety.md): em and
     * en dashes become commas, one line, cut at $max bytes; HTML tags are
     * taken out and a link becomes "[link]", because a brief is made from
     * other people's messages and is never a place for a link.
     */
    private function cleanText(string $value, int $max): string
    {
        return (new OutputValidator())->text($value, $this->textRules($max));
    }

    private function textRules(int $max): TextRules
    {
        return new TextRules(
            maxChars: $max,
            maxBytes: $max,
            cutWhenTooLong: true,
            forbidden: TextRules::NEUTRALISE,
            forbiddenReplacement: ', ',
            urls: TextRules::NEUTRALISE,
            html: TextRules::NEUTRALISE,
            singleLine: true,
        );
    }
}
