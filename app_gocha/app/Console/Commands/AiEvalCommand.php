<?php

namespace App\Console\Commands;

use App\Services\CatchUp\Attention\Eval\AttentionEvaluator;
use Illuminate\Console\Command;
use Throwable;

/**
 * 4-06: measures attention detection on the labelled set
 * (docs/design/ai-pipeline.md section 15).
 *
 * Without `--live` nothing is sent anywhere: the answers recorded in the
 * fixture are replayed, which checks the harness and the rules, not the
 * model. `--live` sends the fixture's made-up conversations to the provider
 * (paid) and is the only way this command reaches it.
 */
class AiEvalCommand extends Command
{
    protected $signature = 'gocha:ai-eval
        {suite : The set to run. Only "attention" exists}
        {--live : Call the real model (paid). Without it the recorded answers are used and nothing is sent}
        {--fixture= : Path of another labelled set}
        {--enforce : Fail when a signal is below the thresholds in gocha.attention.eval.thresholds}
        {--json : Print the result as JSON}';

    protected $description = 'Run an AI evaluation set and print precision and recall per signal.';

    public function handle(AttentionEvaluator $evaluator): int
    {
        if ($this->argument('suite') !== 'attention') {
            $this->error('Unknown suite. Use: gocha:ai-eval attention');

            return self::INVALID;
        }

        $live = (bool) $this->option('live');
        $path = (string) ($this->option('fixture') ?: config('gocha.attention.eval.fixture'));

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

    private static function number(?float $value): string
    {
        return $value === null ? 'n/a' : number_format($value, 2);
    }
}
