<?php

namespace Tests\Feature;

use App\Models\AiBudgetCounter;
use App\Models\AiUsageLedger;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * AI budgets under real concurrency (4-01, docs/design/ai-pipeline.md section
 * 5): several PHP processes, each with its own connection, spend at the same
 * moment. A spend is a conditional UPDATE per counter inside one transaction,
 * so the row lock of the first spender makes the others see the new total:
 * exactly as many calls pass as the budget holds, and a refused call leaves
 * nothing on the other counters. Skipped on SQLite (no row locks); CI runs it
 * in the job "API row-lock tests (MariaDB)".
 *
 * Run: DB_CONNECTION=mysql DB_DATABASE=<empty test db> php artisan test --filter=AiBudgetConcurrencyTest
 * The database is wiped (migrate:fresh) before and after.
 */
class AiBudgetConcurrencyTest extends TestCase
{
    private const WORKERS = 12;

    private const ESTIMATE = 800;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Needs MySQL or MariaDB: SQLite has no row locks.');
        }

        Artisan::call('migrate:fresh');
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            // Committed rows must not leak into the RefreshDatabase tests that run after this one.
            Artisan::call('migrate:fresh');
        }

        parent::tearDown();
    }

    public function test_parallel_spends_of_one_user_stop_exactly_at_the_user_budget(): void
    {
        $results = $this->race(
            ['GOCHA_AI_BUDGET_USER_DAILY_MICROS' => (string) (5 * self::ESTIMATE)],
            fn (int $i) => [42, 'keep'],
        );

        $this->assertSame(5, $this->tally($results, true));
        $this->assertSame(self::WORKERS - 5, $this->tally($results, false, 'user_day'));

        $day = now()->utc()->format('Y-m-d');
        $this->assertSame(5 * self::ESTIMATE, $this->spent('user:42', $day));
        // Each refused call was rolled back on the shared counters too.
        $this->assertSame(5 * self::ESTIMATE, $this->spent('global', $day));
        $this->assertSame(5 * self::ESTIMATE, $this->spent('global', now()->utc()->format('Y-m')));
        $this->assertSame(5 * self::ESTIMATE, $this->spent('feature:catch_up', $day));
        $this->assertSame(5, AiUsageLedger::query()->count());
        $this->assertSame(self::WORKERS - 5, (int) AiBudgetCounter::query()->where('scope', 'user:42')->value('refusals'));
    }

    public function test_parallel_spends_of_many_users_stop_exactly_at_the_global_budget(): void
    {
        // catch_up may spend into 95% of the global budget: 4 calls fit, the 5th does not.
        $results = $this->race(
            ['GOCHA_AI_BUDGET_GLOBAL_DAILY_MICROS' => (string) intdiv(4 * self::ESTIMATE * 100 + 94, 95)],
            fn (int $i) => [100 + $i, 'keep'],
        );

        $this->assertSame(4, $this->tally($results, true));
        $this->assertSame(self::WORKERS - 4, $this->tally($results, false, 'global_day'));

        $day = now()->utc()->format('Y-m-d');
        $this->assertSame(4 * self::ESTIMATE, $this->spent('global', $day));
        $this->assertSame(4 * self::ESTIMATE, $this->spent('global', now()->utc()->format('Y-m')));
        $this->assertSame(4 * self::ESTIMATE, (int) AiBudgetCounter::query()->where('scope', 'like', 'user:%')->sum('spent_micros'));
        $this->assertSame(4, AiUsageLedger::query()->count());
    }

    public function test_parallel_spends_that_settle_and_fail_leave_exact_totals(): void
    {
        // Reserve and finish interleave across workers on the same four rows: no deadlock, no lost update.
        $results = $this->race([], fn (int $i) => [200 + ($i % 3), $i % 2 === 0 ? 'settle' : 'fail']);

        $this->assertSame(self::WORKERS, $this->tally($results, true));

        $expected = (self::WORKERS / 2) * 300 + (self::WORKERS / 2) * self::ESTIMATE;
        $day = now()->utc()->format('Y-m-d');
        $this->assertSame($expected, $this->spent('global', $day));
        $this->assertSame($expected, $this->spent('feature:catch_up', $day));
        $this->assertSame($expected, (int) AiBudgetCounter::query()->where('scope', 'like', 'user:%')->sum('spent_micros'));
        $this->assertSame($expected, (int) AiUsageLedger::query()->sum('cost_micros'));
        $this->assertSame(0, AiUsageLedger::query()->where('status', AiUsageLedger::RESERVED)->count());
    }

    /**
     * @param  array<string, string>  $limits  env overrides read by config/gocha.php in each worker
     * @param  callable(int): array{0: int, 1: string}  $job  worker number => [user id, what to do after the reserve]
     * @return list<array<string, mixed>>
     */
    private function race(array $limits, callable $job): array
    {
        $startAt = microtime(true) + 2.0;
        $env = $limits + [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => config('database.default'),
            'DB_DATABASE' => DB::connection()->getDatabaseName(),
            'CACHE_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'GOCHA_AI_PIPELINE_ENABLED' => 'true',
        ];

        $processes = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            [$userId, $then] = $job($i);
            $process = new Process(
                [PHP_BINARY, base_path('tests/Support/ai_budget_worker.php'), (string) $startAt, (string) $userId, $then],
                base_path(),
                $env,
            );
            $process->setTimeout(60);
            $process->start();
            $processes[] = $process;
        }

        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            $result = json_decode($process->getOutput(), true);
            $this->assertIsArray($result, 'Worker failed: '.$process->getOutput().$process->getErrorOutput());
            $this->assertArrayNotHasKey('error', $result, (string) ($result['error'] ?? ''));
            $results[] = $result;
        }

        return $results;
    }

    /**
     * @param  list<array<string, mixed>>  $results
     */
    private function tally(array $results, bool $ok, ?string $reason = null): int
    {
        return count(array_filter(
            $results,
            fn (array $result) => $result['ok'] === $ok && ($reason === null || ($result['reason'] ?? null) === $reason),
        ));
    }

    private function spent(string $scope, string $period): int
    {
        return (int) AiBudgetCounter::query()->where('scope', $scope)->where('period', $period)->value('spent_micros');
    }
}
