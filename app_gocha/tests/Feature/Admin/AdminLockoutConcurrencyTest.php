<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\ActsAsAdmin;
use Tests\TestCase;

/**
 * The admin lockout under real concurrency: several PHP processes, each with
 * its own connection, send a wrong password for one account at the same
 * moment. The lock state is read, the password checked and the failure
 * counted under one row lock (AdminAuthService::attempt), so exactly
 * `max_attempts` guesses are checked and the rest are refused as locked.
 * Skipped on SQLite (no row locks); CI runs tests/Feature/Admin on MariaDB.
 *
 * Run: DB_CONNECTION=mysql DB_DATABASE=<empty test db> php artisan test --filter=AdminLockoutConcurrencyTest
 * The database is wiped (migrate:fresh) before and after. The workers read the
 * config files: max_attempts is the default 5.
 */
class AdminLockoutConcurrencyTest extends TestCase
{
    use ActsAsAdmin;

    private const WORKERS = 12;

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
            // Committed rows (and the append-only audit log) must not leak into
            // the RefreshDatabase tests that run after this one.
            Artisan::call('migrate:fresh');
        }

        parent::tearDown();
    }

    public function test_parallel_wrong_passwords_check_no_more_than_the_limit(): void
    {
        $account = $this->makeAdmin();
        $startAt = microtime(true) + 2.0;
        $env = [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => config('database.default'),
            'DB_DATABASE' => DB::connection()->getDatabaseName(),
            'CACHE_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'ADMIN_LOGIN_MAX_ATTEMPTS' => '5',
        ];

        $processes = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            $process = new Process(
                [PHP_BINARY, base_path('tests/Support/admin_lockout_worker.php'), (string) $startAt, $account->email, 'wrong password '.$i],
                base_path(),
                $env,
            );
            $process->setTimeout(60);
            $process->start();
            $processes[] = $process;
        }

        foreach ($processes as $process) {
            $process->wait();
            $result = json_decode($process->getOutput(), true);
            $this->assertIsArray($result, 'Worker failed: '.$process->getOutput().$process->getErrorOutput());
            $this->assertArrayNotHasKey('error', $result, (string) ($result['error'] ?? ''));
            $this->assertFalse($result['ok']);
        }

        $count = fn (string $action) => AdminAuditLog::query()->where('action', $action)->where('admin_account_id', $account->id)->count();
        $this->assertSame(5, $count('auth.login_failed'), 'Only the first five guesses may be checked.');
        $this->assertSame(1, $count('auth.locked'));
        $this->assertSame(self::WORKERS - 5, $count('auth.login_refused'));
        $this->assertTrue($account->refresh()->isLocked());
    }
}
