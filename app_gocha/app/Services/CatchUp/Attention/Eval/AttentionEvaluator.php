<?php

namespace App\Services\CatchUp\Attention\Eval;

use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\Prompt\PromptBuilder;
use App\Services\Ai\Prompt\PromptSpec;
use App\Services\CatchUp\Attention\AttentionContext;
use App\Services\CatchUp\Attention\AttentionResolution;
use App\Services\CatchUp\Attention\AttentionSignal;
use App\Services\CatchUp\CatchUpBriefPrompt;
use App\Services\CatchUp\CatchUpBriefValidator;
use Illuminate\Support\Carbon;
use App\Support\CorrelationId;
use InvalidArgumentException;
use RuntimeException;

/**
 * Runs the 4-06 detector over a labelled set and counts, per signal, what it
 * found against what a person marked (docs/design/ai-pipeline.md section 15).
 *
 * A case goes through what production does after the model call: the same
 * prompt (CatchUpBriefPrompt with detection on), the same validator and the
 * same resolution rules, with the brief taken as written just now. A finding
 * is right when its signal and message are both in the case's `expected`.
 *
 * The answer of a case is its `recorded` one (offline: no network, the same
 * result every run; it proves the harness, the validator and the rules, not
 * the model) unless `$live` is set. Live sends the fixture's made-up
 * conversations and nothing else to the provider, so there is no person to
 * ask for consent (AiConsentArchitectureTest lists this file for that
 * reason); it is paid on the shipped path, under the hourly call budget and
 * the breaker of MeteredOpenAiClient.
 *
 * Fixture: {"today": "Y-m-d", "cases": [{"id", "language", "type": "dm|group",
 * "messages": [{"id", "from": "viewer"|name, "day": "Y-m-d", "text"}],
 * "expected": [{"signal", "message"}], "recorded": {the stand-in answer}}]}
 */
class AttentionEvaluator
{
    public const VIEWER = 'viewer';

    public function __construct(private CatchUpBriefValidator $validator, private MeteredOpenAiClient $openAi)
    {
    }

    /**
     * @return array{today: string, cases: list<array<string, mixed>>}
     */
    public static function load(string $path): array
    {
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($decoded) || ! is_array($decoded['cases'] ?? null) || AttentionResolution::day($decoded['today'] ?? null) === null) {
            throw new InvalidArgumentException('Not an attention evaluation set: '.$path);
        }

        $cases = [];
        foreach (array_values($decoded['cases']) as $case) {
            $messages = is_array($case) ? ($case['messages'] ?? null) : null;
            if (! is_array($messages) || $messages === [] || ! is_string($case['id'] ?? null) || ! is_array($case['expected'] ?? null)) {
                throw new InvalidArgumentException('A case needs an id, messages and expected.');
            }
            foreach ($messages as $message) {
                if (! is_array($message) || ! is_int($message['id'] ?? null) || $message['id'] <= 0 || ! is_string($message['from'] ?? null)
                    || ! is_string($message['text'] ?? null) || AttentionResolution::day($message['day'] ?? null) === null) {
                    throw new InvalidArgumentException('Case '.$case['id'].': a message needs id, from, day and text.');
                }
            }
            $ids = array_column($messages, 'id');
            foreach ($case['expected'] as $expected) {
                if (! is_array($expected) || ! AttentionSignal::isSignal($expected['signal'] ?? null) || ! in_array($expected['message'] ?? null, $ids, true)) {
                    throw new InvalidArgumentException('Case '.$case['id'].': expected needs a signal and a message of the case.');
                }
            }
            $cases[] = $case;
        }

        return ['today' => (string) $decoded['today'], 'cases' => $cases];
    }

    /**
     * @param  array{today: string, cases: list<array<string, mixed>>}  $set
     * @return array{
     *     cases: int, failed: int, untyped: int,
     *     signals: array<string, array{tp: int, fp: int, fn: int, precision: float|null, recall: float|null}>,
     *     languages: array<string, array{tp: int, fp: int, fn: int, precision: float|null, recall: float|null}>,
     *     misses: list<array{case: string, signal: string, message: int, error: string}>
     * }
     */
    public function run(array $set, bool $live = false): array
    {
        $today = AttentionResolution::day($set['today'])->setTime(12, 0);
        $signals = array_fill_keys(AttentionSignal::ALL, ['tp' => 0, 'fp' => 0, 'fn' => 0]);
        $languages = [];
        $misses = [];
        $failed = 0;
        $untyped = 0;

        foreach ($set['cases'] as $case) {
            $language = (string) ($case['language'] ?? 'en');
            $languages[$language] ??= ['tp' => 0, 'fp' => 0, 'fn' => 0];

            try {
                $found = $this->detect($case, $live, $today, $untyped);
            } catch (InvalidArgumentException) {
                // An answer the validator refuses finds nothing, as in production (no brief is
                // written). Anything else (the provider failing, a bug) stops the run.
                $failed++;
                $found = [];
            }

            $expected = [];
            foreach ($case['expected'] as $row) {
                $expected[$row['signal'].':'.$row['message']] = true;
            }

            foreach (array_keys($found) as $key) {
                [$signal, $message] = explode(':', $key);
                $outcome = isset($expected[$key]) ? 'tp' : 'fp';
                $signals[$signal][$outcome]++;
                $languages[$language][$outcome]++;
                if ($outcome === 'fp') {
                    $misses[] = ['case' => $case['id'], 'signal' => $signal, 'message' => (int) $message, 'error' => 'unexpected'];
                }
            }
            foreach (array_keys($expected) as $key) {
                if (! isset($found[$key])) {
                    [$signal, $message] = explode(':', $key);
                    $signals[$signal]['fn']++;
                    $languages[$language]['fn']++;
                    $misses[] = ['case' => $case['id'], 'signal' => $signal, 'message' => (int) $message, 'error' => 'missed'];
                }
            }
        }

        ksort($languages);

        return [
            'cases' => count($set['cases']),
            'failed' => $failed,
            'untyped' => $untyped,
            'signals' => array_map(self::score(...), $signals),
            'languages' => array_map(self::score(...), $languages),
            'misses' => $misses,
        ];
    }

    /**
     * Precision and recall from the counts; null when there is nothing to divide by.
     *
     * @param  array{tp: int, fp: int, fn: int}  $counts
     * @return array{tp: int, fp: int, fn: int, precision: float|null, recall: float|null}
     */
    public static function score(array $counts): array
    {
        $found = $counts['tp'] + $counts['fp'];
        $wanted = $counts['tp'] + $counts['fn'];

        return $counts + [
            'precision' => $found > 0 ? round($counts['tp'] / $found, 4) : null,
            'recall' => $wanted > 0 ? round($counts['tp'] / $wanted, 4) : null,
        ];
    }

    /**
     * The signals below a threshold, as "signal precision 0.5 < 0.8". A signal
     * with nothing to measure counts as below: no number is not a pass.
     *
     * @param  array<string, array{precision: float|null, recall: float|null}>  $signals
     * @param  array{precision?: float, recall?: float}  $thresholds
     * @return list<string>
     */
    public static function below(array $signals, array $thresholds): array
    {
        $below = [];
        foreach ($signals as $signal => $score) {
            foreach (['precision', 'recall'] as $metric) {
                $min = (float) ($thresholds[$metric] ?? 0);
                if ($score[$metric] === null) {
                    $below[] = $signal.' '.$metric.' not measured';
                } elseif ($score[$metric] < $min) {
                    $below[] = $signal.' '.$metric.' '.$score[$metric].' < '.$min;
                }
            }
        }

        return $below;
    }

    /**
     * One case: prompt, answer, validator, resolution rules.
     *
     * @param  array<string, mixed>  $case
     * @return array<string, true> "signal:messageId" of every open finding
     */
    private function detect(array $case, bool $live, Carbon $today, int &$untyped): array
    {
        $entries = [];
        $facts = [];
        $viewerLatest = 0;
        $latest = 0;
        foreach ($case['messages'] as $message) {
            $viewer = $message['from'] === self::VIEWER;
            $day = AttentionResolution::day($message['day']);
            $entries[] = [
                'ref' => PromptBuilder::messageReference($message['id']),
                'who' => $message['from'],
                'text' => trim(preg_replace('/\s+/', ' ', $message['text']) ?? $message['text']),
                'viewer' => $viewer,
                'day' => CatchUpBriefPrompt::day($day),
            ];
            $facts[$message['id']] = ['viewer' => $viewer, 'day' => $day->format('Y-m-d'), 'allowed' => true];
            $latest = max($latest, $message['id']);
            if ($viewer) {
                $viewerLatest = max($viewerLatest, $message['id']);
            }
        }

        $prompt = CatchUpBriefPrompt::build(
            PromptBuilder::for(new PromptSpec(CatchUpBriefPrompt::FEATURE, CatchUpBriefPrompt::system(true))),
            $entries,
            true,
            $today,
        );
        if ($live) {
            $answer = $this->openAi->chatJson($prompt, CorrelationId::current(), 'attention-eval', (int) config('gocha.catch_up.max_output_tokens', 600));
        } elseif (is_array($case['recorded'] ?? null)) {
            $answer = $case['recorded'];
        } else {
            throw new RuntimeException('Case '.$case['id'].' has no recorded answer.');
        }
        $validated = $this->validator->validate($answer, $prompt, new AttentionContext($facts));

        $found = [];
        foreach ($validated['items'] ?? [] as $item) {
            if (! isset($item['signal'])) {
                $untyped++;

                continue;
            }
            if (AttentionResolution::isResolved(
                $item['signal'],
                $item['messageId'],
                $item['dueOn'] ?? null,
                ($case['type'] ?? 'dm') === 'dm',
                $viewerLatest,
                $latest,
                $today,
            )) {
                continue;
            }
            $found[$item['signal'].':'.$item['messageId']] = true;
        }

        return $found;
    }
}
