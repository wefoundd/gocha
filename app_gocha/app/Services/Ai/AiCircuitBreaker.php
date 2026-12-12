<?php

namespace App\Services\Ai;

use App\Services\Ai\Tools\ToolSideEffectGuard;
use App\Services\Alerts\SuperAdminAlerter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Circuit breaker around OpenAI (4-01, docs/design/ai-pipeline.md section 7).
 *
 *   closed    calls pass; finished calls are counted per minute.
 *   open      every call is refused until `retryAt`. Opened when, inside the
 *             window, at least `min_calls` finished and the share that failed
 *             (or was slow) reached the limit, or at once when the key is rejected.
 *   half-open after `retryAt`: one probe call per `probe_seconds` passes. If it
 *             succeeds the breaker closes; if it fails it opens again for twice as long.
 *
 * Only active while the pipeline flag is on, so nothing changes with the flag
 * off. State lives in the cache: it is a safety heuristic, a lost or raced
 * update costs a few calls, never money past a budget (budgets are in the database).
 */
class AiCircuitBreaker
{
    public const CLOSED = 'closed';

    public const OPEN = 'open';

    public const HALF_OPEN = 'half_open';

    /** admit(): the call may go, the breaker is closed. */
    public const PASS = 'pass';

    /** admit(): the call may go as the one half-open probe; release the slot when it ends. */
    public const PROBE = 'probe';

    /** admit(): refused, nothing may be sent. */
    public const REFUSED = 'refused';

    public const REASON_ERROR_RATE = 'error_rate';

    public const REASON_LATENCY = 'latency';

    public const REASON_AUTH = 'auth';

    public const REASON_PROBE_FAILED = 'probe_failed';

    private const KEY = 'ai:breaker';

    private const GENERATION_KEY = 'ai:breaker:generation';

    private const PROBE_KEY = 'ai:breaker:probe';

    public function __construct(private SuperAdminAlerter $alerts) {}

    public function active(): bool
    {
        return (bool) config('gocha.ai_pipeline.enabled');
    }

    /** Open and still inside the pause. Does not take the probe slot. */
    public function blocked(): bool
    {
        if (! $this->active()) {
            return false;
        }
        $state = $this->stored();

        return $state !== null && now()->getTimestamp() < (int) $state['retry_at'];
    }

    /**
     * Ask before a call. In half-open exactly one caller per probe period gets
     * true; that call's outcome decides the next state.
     */
    public function allow(): bool
    {
        return $this->admit() !== self::REFUSED;
    }

    /**
     * Ask before a call, and learn whether it is the half-open probe. The
     * probe holds a slot that lasts at least as long as the slowest OpenAI
     * call can take, so a second probe cannot start while the first one is
     * still waiting; the caller releases it when the call ends (releaseProbe).
     *
     * @return self::PASS|self::PROBE|self::REFUSED
     */
    public function admit(): string
    {
        // Its cache writes are bookkeeping: allowed while an AI tool runs (4-04).
        return ToolSideEffectGuard::bookkeeping(fn (): string => $this->admitNow());
    }

    private function admitNow(): string
    {
        if (! $this->active()) {
            return self::PASS;
        }
        $state = $this->stored();
        if ($state === null) {
            return self::PASS;
        }
        if (now()->getTimestamp() < (int) $state['retry_at']) {
            return self::REFUSED;
        }

        if (! Cache::add(self::PROBE_KEY, 1, $this->probeHoldSeconds())) {
            return self::REFUSED;
        }
        Log::info('gocha.ai_pipeline.breaker_half_open', ['reason' => $state['reason']]);

        return self::PROBE;
    }

    /**
     * The probe call ended. If its outcome already opened or closed the
     * breaker this changes nothing; if it decided nothing (a request we built
     * wrongly, an error before sending) the next caller may probe.
     */
    public function releaseProbe(): void
    {
        ToolSideEffectGuard::bookkeeping(fn () => $this->releaseProbeNow());
    }

    private function releaseProbeNow(): void
    {
        Cache::forget(self::PROBE_KEY);
    }

    /**
     * How long the probe slot is held if its holder never releases it (the
     * worker died): the probe period, or the longest an OpenAI call of this
     * app can take, whichever is longer. Chat calls try up to 3 times with 2 s
     * between; transcription and business drafts try once.
     */
    public function probeHoldSeconds(): int
    {
        $connect = max(0, (int) config('gocha.openai.connect_timeout', 5));
        $chat = 3 * (max(0, (int) config('gocha.openai.timeout', 20)) + $connect) + 2 * 2;
        $transcribe = max(0, (int) config('gocha.transcription.timeout', 60)) + $connect;
        $extract = max(0, (int) config('gocha.business_extraction.timeout', 70)) + $connect;

        return max($this->setting('probe_seconds', 60), $chat, $transcribe, $extract) + 5;
    }

    public function recordSuccess(int $latencyMs, ?int $slowMs = null): void
    {
        ToolSideEffectGuard::bookkeeping(fn () => $this->recordSuccessNow($latencyMs, $slowMs));
    }

    private function recordSuccessNow(int $latencyMs, ?int $slowMs): void
    {
        if (! $this->active()) {
            return;
        }

        $slow = $slowMs !== null && $latencyMs > $slowMs;
        $this->bump('calls');
        if ($slow) {
            $this->bump('slow');
        }

        $state = $this->stored();
        if ($state !== null) {
            // A call that began before the breaker opened says nothing about recovery.
            if (now()->getTimestamp() < (int) $state['retry_at']) {
                return;
            }
            if ($slow) {
                $this->open(self::REASON_PROBE_FAILED, (int) $state['trips'] + 1);

                return;
            }
            $this->close('probe_ok');

            return;
        }

        if ($slow) {
            $this->evaluate();
        }
    }

    /**
     * @param  bool  $auth  OpenAI said invalid_api_key: every call would fail, so open at once
     */
    public function recordFailure(bool $auth = false): void
    {
        ToolSideEffectGuard::bookkeeping(fn () => $this->recordFailureNow($auth));
    }

    private function recordFailureNow(bool $auth): void
    {
        if (! $this->active()) {
            return;
        }

        $this->bump('calls');
        $this->bump('failures');

        $state = $this->stored();
        if ($state !== null) {
            if (now()->getTimestamp() >= (int) $state['retry_at']) {
                $this->open($auth ? self::REASON_AUTH : self::REASON_PROBE_FAILED, (int) $state['trips'] + 1);
            }

            return;
        }

        if ($auth) {
            $this->open(self::REASON_AUTH, 1);

            return;
        }

        $this->evaluate();
    }

    /**
     * Close it by hand (admin action). Returns the state it had.
     *
     * @return array<string, mixed>
     */
    public function reset(): array
    {
        $before = $this->status();
        $this->close('reset');

        return $before;
    }

    /**
     * @return array{state: string, reason: string|null, openedAt: int|null, retryAt: int|null, trips: int,
     *               calls: int, failures: int, slow: int, legacyBudgetCircuit: bool, active: bool}
     */
    public function status(): array
    {
        $state = $this->stored();
        $window = $this->window();
        $name = self::CLOSED;
        if ($state !== null) {
            $name = now()->getTimestamp() < (int) $state['retry_at'] ? self::OPEN : self::HALF_OPEN;
        }

        return [
            'state' => $name,
            'reason' => $state['reason'] ?? null,
            'openedAt' => isset($state['opened_at']) ? (int) $state['opened_at'] : null,
            'retryAt' => isset($state['retry_at']) ? (int) $state['retry_at'] : null,
            'trips' => (int) ($state['trips'] ?? 0),
            'calls' => $window['calls'],
            'failures' => $window['failures'],
            'slow' => $window['slow'],
            // The older hourly call budget of MeteredOpenAiClient (closes itself when the hour ends).
            'legacyBudgetCircuit' => (bool) Cache::get('openai:circuit'),
            'active' => $this->active(),
        ];
    }

    private function evaluate(): void
    {
        $window = $this->window();
        if ($window['calls'] < $this->setting('min_calls', 10)) {
            return;
        }

        if ($window['failures'] * 100 >= $window['calls'] * $this->setting('failure_percent', 50)) {
            $this->open(self::REASON_ERROR_RATE, 1);
        } elseif ($window['slow'] * 100 >= $window['calls'] * $this->setting('slow_percent', 60)) {
            $this->open(self::REASON_LATENCY, 1);
        }
    }

    private function open(string $reason, int $trips): void
    {
        $base = max(1, $this->setting('open_seconds', 120));
        $max = max($base, $this->setting('max_open_seconds', 900));
        $pause = (int) min($max, $base * (2 ** min(10, max(0, $trips - 1))));
        $now = now()->getTimestamp();

        Cache::forever(self::KEY, [
            'reason' => $reason,
            'opened_at' => $now,
            'retry_at' => $now + $pause,
            'trips' => $trips,
        ]);
        Cache::forget(self::PROBE_KEY);

        Log::warning('gocha.ai_pipeline.breaker_opened', ['reason' => $reason, 'trips' => $trips, 'pause_seconds' => $pause]);
        $this->alerts->send(
            'ai-pipeline',
            'ai-breaker-open',
            'OpenAI circuit breaker opened ('.$reason.'). AI calls pause for '.$pause.' seconds, then one probe call is tried.',
        );
    }

    private function close(string $why): void
    {
        Cache::forget(self::KEY);
        Cache::forget(self::PROBE_KEY);
        // A new generation: the failures that opened it do not count against the next window.
        Cache::forever(self::GENERATION_KEY, $this->generation() + 1);

        Log::info('gocha.ai_pipeline.breaker_closed', ['why' => $why]);
    }

    /** @return array{reason: string, opened_at: int, retry_at: int, trips: int}|null */
    private function stored(): ?array
    {
        $state = Cache::get(self::KEY);

        return is_array($state) && isset($state['retry_at']) ? $state : null;
    }

    private function generation(): int
    {
        return (int) Cache::get(self::GENERATION_KEY, 0);
    }

    private function bump(string $kind): void
    {
        $key = $this->bucket($kind, now()->format('YmdHi'));
        Cache::add($key, 0, $this->setting('window_seconds', 300) + 120);
        Cache::increment($key);
    }

    /** @return array{calls: int, failures: int, slow: int} */
    private function window(): array
    {
        $minutes = max(1, (int) ceil($this->setting('window_seconds', 300) / 60));
        $totals = ['calls' => 0, 'failures' => 0, 'slow' => 0];

        for ($i = 0; $i < $minutes; $i++) {
            $minute = now()->subMinutes($i)->format('YmdHi');
            foreach (array_keys($totals) as $kind) {
                $totals[$kind] += (int) Cache::get($this->bucket($kind, $minute), 0);
            }
        }

        return $totals;
    }

    private function bucket(string $kind, string $minute): string
    {
        return 'ai:breaker:'.$this->generation().':'.$kind.':'.$minute;
    }

    private function setting(string $name, int $default): int
    {
        return (int) config('gocha.ai_pipeline.breaker.'.$name, $default);
    }
}
