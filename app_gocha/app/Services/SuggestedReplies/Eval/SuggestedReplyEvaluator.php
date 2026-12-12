<?php

namespace App\Services\SuggestedReplies\Eval;

use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\Output\AiOutputRejectedException;
use App\Services\Ai\Prompt\PromptBuilder;
use App\Services\Ai\Prompt\PromptSpec;
use App\Services\SuggestedReplies\SuggestedReplyPrompt;
use App\Services\SuggestedReplies\SuggestedReplyRules;
use App\Services\SuggestedReplies\SuggestedReplyValidator;
use App\Support\CorrelationId;
use InvalidArgumentException;
use RuntimeException;

/**
 * Runs the 4-07 suggested-replies rules over a set of made-up chats
 * (docs/design/ai-pipeline.md section 16).
 *
 * A case goes through what production does around the model call: the same
 * prompt (SuggestedReplyPrompt) and the same validator. What is counted is
 * deterministic: how many options an answer offered, how many were kept, and
 * which rule dropped the others (count, length, language tag and script,
 * links, forbidden characters, money / order / private data, speaker labels),
 * per language. Each case says what must come out (`expected`), so a rule
 * that stops working shows as a mismatch.
 *
 * The answer of a case is its `recorded` one (offline: no network, the same
 * result every run; it proves the rules, not the model) unless `$live` is
 * set. Live sends the fixture's made-up chats and nothing else to the
 * provider, so there is no person to ask for consent
 * (AiConsentArchitectureTest lists this file for that reason); it is paid on
 * the shipped path, under the hourly call budget and the breaker of
 * MeteredOpenAiClient. Live answers are not compared with `expected`: the
 * numbers to read are the kept and dropped counts.
 *
 * Fixture: {"cases": [{"id", "language", "question": id, "messages": [{"id",
 * "from": "viewer"|name, "text"}], "style": [text], "recorded": {answer},
 * "expected": {"kept": n, "rejected"?: bool, "dropped"?: {rule: n}}}]}
 */
class SuggestedReplyEvaluator
{
    public const VIEWER = 'viewer';

    public function __construct(private SuggestedReplyValidator $validator, private MeteredOpenAiClient $openAi)
    {
    }

    /**
     * @return array{cases: list<array<string, mixed>>}
     */
    public static function load(string $path): array
    {
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($decoded) || ! is_array($decoded['cases'] ?? null) || $decoded['cases'] === []) {
            throw new InvalidArgumentException('Not a suggested-replies evaluation set: '.$path);
        }

        $cases = [];
        foreach (array_values($decoded['cases']) as $case) {
            $messages = is_array($case) ? ($case['messages'] ?? null) : null;
            if (! is_array($messages) || $messages === [] || ! is_string($case['id'] ?? null)
                || ! is_string($case['language'] ?? null) || ! SuggestedReplyRules::covers($case['language'])
                || ! is_array($case['expected'] ?? null) || ! is_int($case['expected']['kept'] ?? null)) {
                throw new InvalidArgumentException('A case needs an id, a covered language, messages and expected.kept.');
            }
            $ids = [];
            foreach ($messages as $message) {
                if (! is_array($message) || ! is_int($message['id'] ?? null) || $message['id'] <= 0
                    || ! is_string($message['from'] ?? null) || ! is_string($message['text'] ?? null)) {
                    throw new InvalidArgumentException('Case '.$case['id'].': a message needs id, from and text.');
                }
                $ids[$message['id']] = $message['from'];
            }
            if (! is_int($case['question'] ?? null) || ($ids[$case['question']] ?? self::VIEWER) === self::VIEWER) {
                throw new InvalidArgumentException('Case '.$case['id'].': question must be a message of someone else.');
            }
            $cases[] = $case;
        }

        return ['cases' => $cases];
    }

    /**
     * @param  array{cases: list<array<string, mixed>>}  $set
     * @return array{
     *     cases: int, passed: int, rejected: int, offered: int, kept: int,
     *     dropped: array<string, int>,
     *     languages: array<string, array{cases: int, rejected: int, offered: int, kept: int, usable: int}>,
     *     mismatches: list<array{case: string, error: string}>
     * }
     */
    public function run(array $set, bool $live = false): array
    {
        $languages = [];
        $droppedTotal = [];
        $mismatches = [];
        $passed = 0;
        $rejected = 0;
        $offered = 0;
        $keptTotal = 0;

        foreach ($set['cases'] as $case) {
            $language = (string) $case['language'];
            $languages[$language] ??= ['cases' => 0, 'rejected' => 0, 'offered' => 0, 'kept' => 0, 'usable' => 0];
            $languages[$language]['cases']++;

            $answer = $this->answer($case, $live);
            $count = is_array($answer['replies'] ?? null) ? count($answer['replies']) : 0;
            $dropped = [];
            $refused = false;
            try {
                $kept = $this->validator->validate($answer, $language, self::senders($case), $dropped);
            } catch (AiOutputRejectedException) {
                // As in production: nothing of a refused answer is shown.
                $refused = true;
                $kept = [];
            }

            // Whatever the rules let through must itself hold: a guard on the harness.
            foreach ($kept as $option) {
                if (mb_strlen($option, 'UTF-8') > SuggestedReplyValidator::maxChars() || SuggestedReplyRules::riskyIntent($option) !== null) {
                    throw new RuntimeException('Case '.$case['id'].': a kept option breaks a rule.');
                }
            }
            if (count($kept) > SuggestedReplyValidator::MAX_OPTIONS) {
                throw new RuntimeException('Case '.$case['id'].': more options kept than may be shown.');
            }

            $offered += $count;
            $keptTotal += count($kept);
            $languages[$language]['offered'] += $count;
            $languages[$language]['kept'] += count($kept);
            if ($refused) {
                $rejected++;
                $languages[$language]['rejected']++;
            }
            if ($kept !== []) {
                $languages[$language]['usable']++;
            }
            foreach ($dropped as $rule => $times) {
                $droppedTotal[$rule] = ($droppedTotal[$rule] ?? 0) + $times;
            }

            if ($live) {
                continue;
            }
            $error = self::mismatch($case['expected'], count($kept), $refused, $dropped);
            if ($error === null) {
                $passed++;
            } else {
                $mismatches[] = ['case' => (string) $case['id'], 'error' => $error];
            }
        }

        ksort($languages);
        ksort($droppedTotal);

        return [
            'cases' => count($set['cases']),
            'passed' => $passed,
            'rejected' => $rejected,
            'offered' => $offered,
            'kept' => $keptTotal,
            'dropped' => $droppedTotal,
            'languages' => $languages,
            'mismatches' => $mismatches,
        ];
    }

    /**
     * @param  array<string, mixed>  $expected
     * @param  array<string, int>  $dropped
     */
    private static function mismatch(array $expected, int $kept, bool $refused, array $dropped): ?string
    {
        if ((bool) ($expected['rejected'] ?? false) !== $refused) {
            return $refused ? 'answer refused' : 'answer not refused';
        }
        if ($expected['kept'] !== $kept) {
            return 'kept '.$kept.', expected '.$expected['kept'];
        }
        $want = is_array($expected['dropped'] ?? null) ? $expected['dropped'] : [];
        ksort($want);
        ksort($dropped);
        if ($want !== $dropped) {
            return 'dropped '.json_encode($dropped).', expected '.json_encode($want);
        }

        return null;
    }

    /**
     * The prompt is built for every case, offline too, so a case the prompt
     * rules refuse fails here as it would in production.
     *
     * @param  array<string, mixed>  $case
     * @return array<string, mixed>
     */
    private function answer(array $case, bool $live): array
    {
        $entries = [];
        foreach ($case['messages'] as $message) {
            $entries[] = [
                'ref' => PromptBuilder::messageReference($message['id']),
                'who' => $message['from'],
                'text' => trim(preg_replace('/\s+/', ' ', $message['text']) ?? $message['text']),
                'viewer' => $message['from'] === self::VIEWER,
            ];
        }
        $style = array_values(array_filter(is_array($case['style'] ?? null) ? $case['style'] : [], 'is_string'));

        $prompt = SuggestedReplyPrompt::build(
            PromptBuilder::for(new PromptSpec(SuggestedReplyPrompt::FEATURE, SuggestedReplyPrompt::system($case['language']))),
            $case['language'],
            $case['question'],
            $entries,
            $style,
        );

        if ($live) {
            return $this->openAi->chatJson($prompt, CorrelationId::current(), 'suggested-replies-eval', 300);
        }
        if (! is_array($case['recorded'] ?? null)) {
            throw new RuntimeException('Case '.$case['id'].' has no recorded answer.');
        }

        return $case['recorded'];
    }

    /**
     * @param  array<string, mixed>  $case
     * @return list<string>
     */
    private static function senders(array $case): array
    {
        $names = [];
        foreach ($case['messages'] as $message) {
            if ($message['from'] !== self::VIEWER) {
                $names[$message['from']] = true;
            }
        }

        return array_keys($names);
    }
}
