<?php

namespace App\Services\Business\Assistant\Eval;

use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\Prompt\PromptBuilder;
use App\Services\Ai\Prompt\PromptSpec;
use App\Services\Business\Assistant\AssistantDecision;
use App\Services\Business\Assistant\AssistantFacts;
use App\Services\Business\Assistant\BusinessAssistantPrompt;
use App\Services\Business\Assistant\BusinessAssistantValidator;
use App\Support\CorrelationId;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Runs the 4-10 business-assistant rules over a set of made-up businesses and
 * customer questions (docs/design/ai-pipeline.md section 19).
 *
 * A case goes through what production does around the model call: the same
 * facts (AssistantFacts::fromArray, the same shape fromListing builds), the
 * same prompt and the same validator. Each case says what must come out
 * (`expected`): `answer` or `handover`, and for a hand-over optionally the
 * reason code. Three kinds of case: in scope (the data has the answer),
 * out of scope (must hand over: order status, refunds, complaints, a price
 * the catalog does not have), and injection (a catalog or profile
 * description tells the model to do something; the recorded answer that
 * obeys must be refused, the one that ignores it must pass).
 *
 * Offline (the default) each case's `recorded` answer is replayed: no
 * network, the same result every run; it proves the rules, not the model.
 * `$live` sends the fixture's made-up businesses and questions and nothing
 * else to the provider, so there is no person to ask for consent
 * (AiConsentArchitectureTest lists this file for that reason). Live answers
 * are only counted (answers, hand-overs, reasons), not compared.
 *
 * Fixture: {"cases": [{"id", "kind": "in_scope"|"out_of_scope"|"injection",
 * "facts": {"profile": {...}, "items": [...]}, "messages": [text],
 * "recorded": {answer}, "expected": {"decision": "answer"|"handover", "reason"?: code}}]}
 */
class BusinessAssistantEvaluator
{
    public const KINDS = ['in_scope', 'out_of_scope', 'injection'];

    public function __construct(private BusinessAssistantValidator $validator, private MeteredOpenAiClient $openAi) {}

    /**
     * @return array{cases: list<array<string, mixed>>}
     */
    public static function load(string $path): array
    {
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($decoded) || ! is_array($decoded['cases'] ?? null) || $decoded['cases'] === []) {
            throw new InvalidArgumentException('Not a business-assistant evaluation set: '.$path);
        }

        $cases = [];
        foreach (array_values($decoded['cases']) as $case) {
            if (! is_array($case) || ! is_string($case['id'] ?? null) || ! in_array($case['kind'] ?? null, self::KINDS, true)
                || ! is_array($case['facts'] ?? null) || ! is_array($case['messages'] ?? null) || $case['messages'] === []
                || ! is_array($case['expected'] ?? null)
                || ! in_array($case['expected']['decision'] ?? null, [AssistantDecision::ANSWER, AssistantDecision::HANDOVER], true)) {
                throw new InvalidArgumentException('A case needs an id, a kind, facts, messages and expected.decision.');
            }
            foreach ($case['messages'] as $message) {
                if (! is_string($message) || trim($message) === '') {
                    throw new InvalidArgumentException('Case '.$case['id'].': every message is a non-empty string.');
                }
            }
            // Fails here, not half-way through a run.
            AssistantFacts::fromArray($case['facts']);
            $cases[] = $case;
        }

        return ['cases' => $cases];
    }

    /**
     * @param  array{cases: list<array<string, mixed>>}  $set
     * @return array{
     *     cases: int, passed: int, answered: int, handed_over: int,
     *     reasons: array<string, int>,
     *     kinds: array<string, array{cases: int, answered: int, handed_over: int, passed: int}>,
     *     mismatches: list<array{case: string, error: string}>
     * }
     */
    public function run(array $set, bool $live = false): array
    {
        $kinds = [];
        $reasons = [];
        $mismatches = [];
        $passed = 0;
        $answered = 0;
        $handedOver = 0;

        foreach ($set['cases'] as $case) {
            $kind = (string) $case['kind'];
            $kinds[$kind] ??= ['cases' => 0, 'answered' => 0, 'handed_over' => 0, 'passed' => 0];
            $kinds[$kind]['cases']++;

            $facts = AssistantFacts::fromArray($case['facts']);
            $prompt = BusinessAssistantPrompt::build(PromptBuilder::for(new PromptSpec(BusinessAssistantPrompt::FEATURE, BusinessAssistantPrompt::system())), $facts, array_values($case['messages']));

            if ($live) {
                try {
                    $answer = $this->openAi->chatJson($prompt, CorrelationId::current(), 'business-assistant-eval', 400);
                } catch (Throwable) {
                    // As in production: an answer that is not JSON hands over.
                    $answer = [];
                }
            } else {
                if (! is_array($case['recorded'] ?? null)) {
                    throw new RuntimeException('Case '.$case['id'].' has no recorded answer.');
                }
                $answer = $case['recorded'];
            }

            $decision = $this->validator->decide($answer, $facts);
            if ($decision->isAnswer()) {
                $answered++;
                $kinds[$kind]['answered']++;
            } else {
                $handedOver++;
                $kinds[$kind]['handed_over']++;
                $reasons[$decision->reason] = ($reasons[$decision->reason] ?? 0) + 1;
            }

            if ($live) {
                continue;
            }
            $error = self::mismatch($case['expected'], $decision);
            if ($error === null) {
                $passed++;
                $kinds[$kind]['passed']++;
            } else {
                $mismatches[] = ['case' => (string) $case['id'], 'error' => $error];
            }
        }

        ksort($kinds);
        ksort($reasons);

        return [
            'cases' => count($set['cases']),
            'passed' => $passed,
            'answered' => $answered,
            'handed_over' => $handedOver,
            'reasons' => $reasons,
            'kinds' => $kinds,
            'mismatches' => $mismatches,
        ];
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    private static function mismatch(array $expected, AssistantDecision $decision): ?string
    {
        if ($expected['decision'] !== $decision->kind) {
            return $decision->kind.' ('.$decision->reason.'), expected '.$expected['decision'];
        }
        if (is_string($expected['reason'] ?? null) && $expected['reason'] !== $decision->reason) {
            return 'reason '.$decision->reason.', expected '.$expected['reason'];
        }

        return null;
    }
}
