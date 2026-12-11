<?php

/*
 * One concurrent spender for AiBudgetConcurrencyTest. Runs as its own PHP
 * process with its own database connection, waits for the shared start time,
 * tries to take one call from the AI budgets and prints the outcome as JSON.
 * No model is called.
 *
 * Usage: php ai_budget_worker.php <start-at-unix-micro> <user id> <then: settle|fail|keep>
 */

use App\Services\Ai\Pipeline\AiBudget;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Pipeline\AiRefusedException;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $startAt, $userId, $then] = $argv;
$budget = $app->make(AiBudget::class);

$wait = (float) $startAt - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    $reservation = $budget->reserve(AiFeature::CATCH_UP, (int) $userId, null, 'cheap', 'gpt-4o-mini', 'concurrency-test');
    if ($then === 'settle') {
        // 2000 input tokens of gpt-4o-mini = 300 micro-dollars, below the estimate.
        $budget->settle($reservation, 2000, 0);
    } elseif ($then === 'fail') {
        $budget->fail($reservation);
    }
    echo json_encode(['ok' => true]);
} catch (AiRefusedException $e) {
    echo json_encode(['ok' => false, 'reason' => $e->reason]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e::class.': '.$e->getMessage()]);
}
