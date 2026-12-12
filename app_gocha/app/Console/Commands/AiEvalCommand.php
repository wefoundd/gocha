<?php

namespace App\Console\Commands;

use App\Services\Business\Assistant\Eval\BusinessAssistantEvaluator;
use App\Services\CatchUp\Attention\Eval\AttentionEvaluator;
use App\Services\SuggestedReplies\Eval\SuggestedReplyEvaluator;
use Illuminate\Console\Command;
use Throwable;

/**
 * 4-06: measures attention detection on the labelled set
 * (docs/design/ai-pipeline.md section 15). 4-07: runs the suggested-replies
 * rules over their set (section 17). 4-10: the business-assistant grounding
 * rules over theirs (section 18).
 *
 * Without `--live` nothing is sent anywhere: the answers recorded in the
 * fixture are replayed, which checks the harness and the rules, not the
 * model. `--live` sends the fixture's made-up conversations to the provider
 * (paid) and is the only way this command reaches it; it is refused in
 * production and for a fixture outside resources/ai-eval/ (liveRefusal).
 */
class AiEvalCommand extends Command
{
    protected $signature = 'gocha:ai-eval
        {suite : The set to run: "attention", "suggested-replies" or "business-assistant"}
        {--live : Call the real model (paid). Without it the recorded answers are used and nothing is sent}
        {--fixture= : Path of another labelled set}
        {--enforce : Fail when a signal is below the thresholds in gocha.attention.eval.thresholds (suggested-replies, business-assistant: when a case does not come out as expected)}
        {--json : Print the result as JSON}';

    protected $description = 'Run an AI evaluation set: precision and recall per signal, or the suggested-replies rules.';

    public function handle(AttentionEvaluator $evaluator, SuggestedReplyEvaluator $replies, BusinessAssistantEvaluator $assistant): int
    {
        $suite = $this->argument('suite');
        $fixtures = [
            'attention' => 'gocha.attention.eval.fixture',
            'suggested-replies' => 'gocha.suggested_replies.eval.fixture',
            'business-assistant' => 'gocha.business_assistant.eval.fixture',
        ];
        if (! is_string($suite) || ! array_key_exists($suite, $fixtures)) {
            $this->error('Unknown suite. Use: gocha:ai-eval attention | suggested-replies | business-assistant');

            return self::INVALID;
        }

        $live = (bool) $this->option('live');
        $path = (string) ($this->option('fixture') ?: config($fixtures[$suite]));

        if ($live && ($refusal = $this->liveRefusal($path)) !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }
        if ($live) {
            // The file that was checked, not a path that could be swapped meanwhile.
            $path = (string) realpath($path);
        }

        if ($suite === 'suggested-replies') {
            return $this->suggestedReplies($replies, $path, $live);
        }
        if ($suite === 'business-assistant') {
            return $this->businessAssistant($assistant, $path, $live);
        }

        try {
            $set = AttentionEvaluator::load($path);
            // Only --live makes the evaluator call the provider.
            $result = $evaluator->run($set, $live);
        } catch (Throwable $e) {
            $this->error(trim(preg_replace('/\s+/', ' ', $e->getMessage()) ?? ''));

            return self::FAILURE;
        }

        $thresholds = (array) config('gocha.attention.eval.thresholds', []);
        $below = AttentionEvaluator::below($result['signals'], $thresholds);

        if ($this->option('json')) {
            $this->line((string) json_encode(['mode' => $live ? 'live' : 'offline'] + $result + ['below' => $below]));
        } else {
            $this->line($live
                ? 'mode=live (real model, paid)'
                : 'mode=offline (recorded answers: checks the harness, not the model; nothing was sent)');
            $this->line('cases='.$result['cases'].' rejected_answers='.$result['failed'].' items_without_signal='.$result['untyped']);
            $rows = fn (array $scores) => array_map(
                fn (string $name, array $score) => [$name, $score['tp'], $score['fp'], $score['fn'], self::number($score['precision']), self::number($score['recall'])],
                array_keys($scores),
                $scores,
            );
            $this->table(['signal', 'tp', 'fp', 'fn', 'precision', 'recall'], $rows($result['signals']));
            $this->table(['language', 'tp', 'fp', 'fn', 'precision', 'recall'], $rows($result['languages']));
            foreach ($result['misses'] as $miss) {
                $this->line($miss['error'].' '.$miss['signal'].' case='.$miss['case'].' message='.$miss['message']);
            }
            $this->line('thresholds (placeholders) precision>='.($thresholds['precision'] ?? 0).' recall>='.($thresholds['recall'] ?? 0)
                .($below === [] ? ': met' : ': below: '.implode('; ', $below)));
        }

        return $this->option('enforce') && $below !== [] ? self::FAILURE : self::SUCCESS;
    }

    /**
     * 4-07: the suggested-replies rules (count, length, language, forbidden
     * content) over the set. Offline every case must come out as its
     * `expected` says; live answers are only counted.
     */
    private function suggestedReplies(SuggestedReplyEvaluator $evaluator, string $path, bool $live): int
    {
        try {
            // Only --live makes the evaluator call the provider.
            $result = $evaluator->run(SuggestedReplyEvaluator::load($path), $live);
        } catch (Throwable $e) {
            $this->error(trim(preg_replace('/\s+/', ' ', $e->getMessage()) ?? ''));

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(['mode' => $live ? 'live' : 'offline'] + $result));
        } else {
            $this->line($live
                ? 'mode=live (real model, paid)'
                : 'mode=offline (recorded answers: checks the rules, not the model; nothing was sent)');
            $this->line('cases='.$result['cases'].' rejected_answers='.$result['rejected'].' options_offered='.$result['offered'].' options_kept='.$result['kept']
                .($live ? '' : ' as_expected='.$result['passed']));
            $this->table(['language', 'cases', 'rejected', 'offered', 'kept', 'with a reply'], array_map(
                fn (string $language, array $row) => [$language, $row['cases'], $row['rejected'], $row['offered'], $row['kept'], $row['usable']],
                array_keys($result['languages']),
                $result['languages'],
            ));
            $this->table(['dropped by', 'options'], array_map(fn (string $rule, int $count) => [$rule, $count], array_keys($result['dropped']), $result['dropped']));
            foreach ($result['mismatches'] as $miss) {
                $this->line('mismatch case='.$miss['case'].' '.$miss['error']);
            }
        }

        return $this->option('enforce') && $result['mismatches'] !== [] ? self::FAILURE : self::SUCCESS;
    }

    /**
     * 4-10: the business-assistant grounding rules over the set (in scope,
     * out of scope, injection). Offline every case must come out as its
     * `expected` says; live answers are only counted.
     */
    private function businessAssistant(BusinessAssistantEvaluator $evaluator, string $path, bool $live): int
    {
        try {
            // Only --live makes the evaluator call the provider.
            $result = $evaluator->run(BusinessAssistantEvaluator::load($path), $live);
        } catch (Throwable $e) {
            $this->error(trim(preg_replace('/\s+/', ' ', $e->getMessage()) ?? ''));

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(['mode' => $live ? 'live' : 'offline'] + $result));
        } else {
            $this->line($live
                ? 'mode=live (real model, paid)'
                : 'mode=offline (recorded answers: checks the rules, not the model; nothing was sent)');
            $this->line('cases='.$result['cases'].' answered='.$result['answered'].' handed_over='.$result['handed_over']
                .($live ? '' : ' as_expected='.$result['passed']));
            $this->table(['kind', 'cases', 'answered', 'handed over', 'as expected'], array_map(
                fn (string $kind, array $row) => [$kind, $row['cases'], $row['answered'], $row['handed_over'], $live ? 'n/a' : $row['passed']],
                array_keys($result['kinds']),
                $result['kinds'],
            ));
            $this->table(['hand-over reason', 'cases'], array_map(fn (string $reason, int $count) => [$reason, $count], array_keys($result['reasons']), $result['reasons']));
            foreach ($result['mismatches'] as $miss) {
                $this->line('mismatch case='.$miss['case'].' '.$miss['error']);
            }
        }

        return $this->option('enforce') && $result['mismatches'] !== [] ? self::FAILURE : self::SUCCESS;
    }

    /**
     * `--live` sends the fixture to the provider without asking anyone's
     * consent (AiConsentArchitectureTest exempts AttentionEvaluator because it
     * only ever sends made-up text, and SuggestedReplyEvaluator and
     * BusinessAssistantEvaluator likewise). So it runs only where that holds
     * (PR #122 review): never in production, and only for a set that ships in
     * resources/ai-eval/, never an arbitrary path that could hold real
     * messages.
     */
    private function liveRefusal(string $path): ?string
    {
        if (app()->environment('production')) {
            return '--live is refused in production. Run it on a development machine with the shipped set.';
        }

        $root = realpath(resource_path('ai-eval'));
        $file = realpath($path);
        if ($root === false || $file === false || ! is_file($file) || ! str_starts_with($file, $root.DIRECTORY_SEPARATOR)) {
            return '--live only runs a set under resources/ai-eval/.';
        }

        return null;
    }

    private static function number(?float $value): string
    {
        return $value === null ? 'n/a' : number_format($value, 2);
    }
}
