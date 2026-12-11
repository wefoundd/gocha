<?php

namespace App\Services\Ai\Pipeline;

use App\Models\AiBudgetCounter;
use App\Models\AiUsageLedger;
use App\Services\Alerts\SuperAdminAlerter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * AI budgets and the usage ledger (docs/design/ai-pipeline.md section 5).
 * Money is integer micro-dollars. Periods are UTC days and months.
 *
 * A call takes its estimate from four counters in one transaction, always in
 * the same order (global month, global day, feature day, user day). Each take
 * is one conditional UPDATE (`spent + cost <= limit`), so two workers cannot
 * both pass the last slot: the second UPDATE waits for the first row lock,
 * then sees the new total. If any counter refuses, the whole transaction is
 * rolled back and nothing is spent. After the call the estimate is corrected
 * to the real cost.
 */
class AiBudget
{
    private const GLOBAL = 'global';

    public function __construct(private SuperAdminAlerter $alerts) {}

    /** Tokens added to a prompt's byte count for the message framing and JSON mode. */
    public const PROMPT_OVERHEAD_TOKENS = 64;

    /**
     * Take the worst case of one call from the budgets. The estimate is the
     * larger of the feature's configured estimate and the price of the whole
     * prompt (its UTF-8 bytes, an upper bound on its tokens, plus
     * PROMPT_OVERHEAD_TOKENS) and of every output token it may produce, at the
     * chosen model's price. The client refuses a prompt larger than
     * $promptBytes, so a settled call can never cost more than was reserved.
     *
     * @param  int  $promptBytes  AiGate::promptBytes() of the prompt that will be sent
     *
     * @throws AiRefusedException with the budget that said no
     */
    public function reserve(
        string $feature,
        ?int $userId,
        ?int $conversationId,
        string $tier,
        string $model,
        string $correlationId,
        int $promptBytes = 0,
    ): AiReservation {
        $promptBytes = max(0, $promptBytes);
        $maxOutputTokens = AiFeature::maxOutputTokens($feature) ?: max(0, (int) config('gocha.openai.max_tokens', 400));
        $estimate = max(
            AiFeature::estimateMicros($feature),
            AiModelTiers::costMicros($model, $promptBytes + self::PROMPT_OVERHEAD_TOKENS, $maxOutputTokens),
        );
        // One reading of the clock, so the day and the month always belong together.
        $now = now()->utc();
        $day = $now->format('Y-m-d');
        $month = $now->format('Y-m');
        $ceiling = AiFeature::ceilingPercent($feature);

        // [scope, period, limit, refusal reason], in the fixed lock order.
        $takes = [
            [self::GLOBAL, $month, intdiv($this->limit('global_monthly_micros') * $ceiling, 100), AiRefusedException::GLOBAL_MONTH],
            [self::GLOBAL, $day, intdiv($this->limit('global_daily_micros') * $ceiling, 100), AiRefusedException::GLOBAL_DAY],
            ['feature:'.$feature, $day, AiFeature::dailyMicros($feature), AiRefusedException::FEATURE_DAY],
        ];
        if ($userId !== null) {
            $takes[] = ['user:'.$userId, $day, $this->limit('user_daily_micros'), AiRefusedException::USER_DAY];
        }

        $this->ensureCounters($takes);

        try {
            $ledger = DB::transaction(function () use ($takes, $estimate, $feature, $userId, $conversationId, $tier, $model, $day, $month, $correlationId) {
                foreach ($takes as [$scope, $period, $limit, $reason]) {
                    $taken = DB::table('ai_budget_counters')
                        ->where('scope', $scope)
                        ->where('period', $period)
                        ->whereRaw('spent_micros + ? <= ?', [$estimate, $limit])
                        ->update([
                            'spent_micros' => DB::raw('spent_micros + '.$estimate),
                            'calls' => DB::raw('calls + 1'),
                            'updated_at' => now(),
                        ]);

                    if ($taken !== 1) {
                        throw new AiRefusedException($reason, $feature);
                    }
                }

                return AiUsageLedger::query()->create([
                    'feature' => $feature,
                    'user_id' => $userId,
                    'conversation_id' => $conversationId,
                    'tier' => $tier,
                    'model' => $model,
                    'status' => AiUsageLedger::RESERVED,
                    'estimate_micros' => $estimate,
                    'cost_micros' => $estimate,
                    'day' => $day,
                    'month' => $month,
                    'correlation_id' => $correlationId,
                ]);
            }, 3);
        } catch (AiRefusedException $e) {
            $this->refused($e, $takes, $userId, $correlationId);

            throw $e;
        }

        return $this->issue(
            (int) $ledger->id,
            $feature,
            $userId,
            $tier,
            $model,
            $estimate,
            $maxOutputTokens,
            $promptBytes,
            $day,
            $month,
            $correlationId,
        );
    }

    /**
     * Close reservations that were never settled because their worker died
     * between reserve and settle (killed, out of memory, deploy). A call
     * finishes in well under a minute, so a row still `reserved` after
     * $olderThanMinutes has no one left to settle it. It is marked `failed`
     * with cost 0 and its estimate is taken off the counters of the day and
     * month it was charged to (calls stay counted: one may have been sent).
     * Each row is claimed with the same conditional update as settle(), so a
     * late settle and this never both apply, and a second run changes nothing.
     *
     * @return int rows closed
     */
    public function expireStale(int $olderThanMinutes = 15): int
    {
        $cutoff = now()->subMinutes(max(1, $olderThanMinutes));
        $closed = 0;

        AiUsageLedger::query()
            ->where('status', AiUsageLedger::RESERVED)
            ->where('created_at', '<', $cutoff)
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$closed) {
                foreach ($rows as $row) {
                    $reservation = $this->issue(
                        (int) $row->id,
                        (string) $row->feature,
                        $row->user_id !== null ? (int) $row->user_id : null,
                        (string) $row->tier,
                        (string) $row->model,
                        (int) $row->estimate_micros,
                        0,
                        0,
                        (string) $row->day,
                        (string) $row->month,
                        (string) $row->correlation_id,
                    );
                    if ($this->finish($reservation, AiUsageLedger::FAILED, 0)) {
                        $closed++;
                    }
                }
            });

        if ($closed > 0) {
            Log::warning('gocha.ai_pipeline.reservations_expired', ['count' => $closed]);
        }

        return $closed;
    }

    /** The call finished: replace the estimate with the real cost. */
    public function settle(AiReservation $reservation, int $inputTokens, int $outputTokens, ?int $latencyMs = null): int
    {
        $cost = AiModelTiers::costMicros($reservation->model, $inputTokens, $outputTokens);

        $this->finish($reservation, AiUsageLedger::SETTLED, $cost, [
            'input_tokens' => max(0, $inputTokens),
            'output_tokens' => max(0, $outputTokens),
            'latency_ms' => $latencyMs,
        ]);

        return $cost;
    }

    /** The call failed after it was sent. It may have been billed, so the estimate stays spent. */
    public function fail(AiReservation $reservation, ?int $latencyMs = null): void
    {
        $this->finish($reservation, AiUsageLedger::FAILED, $reservation->estimateMicros, ['latency_ms' => $latencyMs]);
    }

    /** Nothing was sent: give the estimate back. */
    public function release(AiReservation $reservation): void
    {
        $this->finish($reservation, AiUsageLedger::RELEASED, 0, [], true);
    }

    /** Share of the global daily budget already spent, 0..100+. */
    public function globalDailyPercent(): int
    {
        $limit = $this->limit('global_daily_micros');
        if ($limit <= 0) {
            return 100;
        }

        return (int) floor($this->spent(self::GLOBAL, now()->utc()->format('Y-m-d')) * 100 / $limit);
    }

    /** True when every call must use the cheap tier (docs: "saver"). */
    public function saverMode(): bool
    {
        $percent = $this->globalDailyPercent();
        $warnAt = (int) config('gocha.ai_pipeline.budgets.warn_percent', 80);

        if ($percent >= $warnAt) {
            $day = now()->utc()->format('Y-m-d');
            if (Cache::add('ai:budget:warned:'.$day, 1, now()->utc()->endOfDay())) {
                Log::warning('gocha.ai_pipeline.budget_warning', ['scope' => 'global_day', 'percent' => $percent]);
                $this->alerts->send(
                    'ai-pipeline',
                    'ai-budget-warning',
                    'AI spend reached '.$percent.'% of the global daily budget ('.$day.' UTC).',
                );
            }
        }

        return $percent >= (int) config('gocha.ai_pipeline.budgets.saver_percent', 80);
    }

    /**
     * For the admin page: every budget with what is left.
     *
     * @return list<array{label: string, scope: string, period: string, limitMicros: int, spentMicros: int, leftMicros: int, calls: int, refusals: int}>
     */
    public function headroom(): array
    {
        $day = now()->utc()->format('Y-m-d');
        $month = now()->utc()->format('Y-m');

        $wanted = [
            ['Global, this month', self::GLOBAL, $month, $this->limit('global_monthly_micros')],
            ['Global, today', self::GLOBAL, $day, $this->limit('global_daily_micros')],
        ];
        foreach (AiFeature::all() as $feature) {
            $wanted[] = ['Feature '.$feature.', today', 'feature:'.$feature, $day, AiFeature::dailyMicros($feature)];
        }

        $counters = AiBudgetCounter::query()
            ->whereIn('period', [$day, $month])
            ->where('scope', 'not like', 'user:%')
            ->get()
            ->keyBy(fn (AiBudgetCounter $row) => $row->scope.'|'.$row->period);

        $rows = [];
        foreach ($wanted as [$label, $scope, $period, $limit]) {
            $counter = $counters->get($scope.'|'.$period);
            $spent = (int) ($counter->spent_micros ?? 0);
            $rows[] = [
                'label' => $label,
                'scope' => $scope,
                'period' => $period,
                'limitMicros' => $limit,
                'spentMicros' => $spent,
                'leftMicros' => max(0, $limit - $spent),
                'calls' => (int) ($counter->calls ?? 0),
                'refusals' => (int) ($counter->refusals ?? 0),
            ];
        }

        return $rows;
    }

    public function userDailyLimit(): int
    {
        return $this->limit('user_daily_micros');
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function finish(AiReservation $reservation, string $status, int $cost, array $extra = [], bool $uncount = false): bool
    {
        return DB::transaction(function () use ($reservation, $status, $cost, $extra, $uncount) {
            // Only a row still reserved is finished, so a repeat does nothing.
            $claimed = DB::table('ai_usage_ledger')
                ->where('id', $reservation->ledgerId)
                ->where('status', AiUsageLedger::RESERVED)
                ->update(array_merge($extra, [
                    'status' => $status,
                    'cost_micros' => $cost,
                    'settled_at' => now(),
                    'updated_at' => now(),
                ]));
            if ($claimed !== 1) {
                return false;
            }

            $delta = $cost - $reservation->estimateMicros;
            if ($delta === 0 && ! $uncount) {
                return true;
            }

            // Same order as reserve(), so the two can never deadlock each other.
            $scopes = [
                [self::GLOBAL, $reservation->month],
                [self::GLOBAL, $reservation->day],
                ['feature:'.$reservation->feature, $reservation->day],
            ];
            if ($reservation->userId !== null) {
                $scopes[] = ['user:'.$reservation->userId, $reservation->day];
            }

            foreach ($scopes as [$scope, $period]) {
                $change = ['updated_at' => now()];
                if ($delta > 0) {
                    $change['spent_micros'] = DB::raw('spent_micros + '.$delta);
                } elseif ($delta < 0) {
                    $back = -$delta;
                    $change['spent_micros'] = DB::raw('CASE WHEN spent_micros >= '.$back.' THEN spent_micros - '.$back.' ELSE 0 END');
                }
                if ($uncount) {
                    $change['calls'] = DB::raw('CASE WHEN calls >= 1 THEN calls - 1 ELSE 0 END');
                }

                DB::table('ai_budget_counters')->where('scope', $scope)->where('period', $period)->update($change);
            }

            return true;
        }, 3);
    }

    /** The one place a reservation is made (its constructor and factory are private). */
    private function issue(
        int $ledgerId,
        string $feature,
        ?int $userId,
        string $tier,
        string $model,
        int $estimateMicros,
        int $maxOutputTokens,
        int $maxPromptBytes,
        string $day,
        string $month,
        string $correlationId,
    ): AiReservation {
        $factory = \Closure::bind(
            static fn (mixed ...$args) => AiReservation::issue(...$args),
            null,
            AiReservation::class,
        );

        return $factory($ledgerId, $feature, $userId, $tier, $model, $estimateMicros, $maxOutputTokens, $maxPromptBytes, $day, $month, $correlationId);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: int, 3: string}>  $takes
     */
    private function ensureCounters(array $takes): void
    {
        // Outside the spend transaction, and only for rows that are missing
        // (the first call of a day, or of a user that day). One row per
        // statement, in the lock order: a multi-row INSERT IGNORE from parallel
        // workers deadlocks on MySQL/MariaDB (AiBudgetConcurrencyTest).
        foreach ($takes as [$scope, $period]) {
            if (DB::table('ai_budget_counters')->where('scope', $scope)->where('period', $period)->exists()) {
                continue;
            }

            $now = now();
            DB::transaction(fn () => DB::table('ai_budget_counters')->insertOrIgnore([
                'scope' => $scope,
                'period' => $period,
                'created_at' => $now,
                'updated_at' => $now,
            ]), 5);
        }
    }

    /**
     * @param  list<array{0: string, 1: string, 2: int, 3: string}>  $takes
     */
    private function refused(AiRefusedException $e, array $takes, ?int $userId, string $correlationId): void
    {
        foreach ($takes as [$scope, $period, $limit, $reason]) {
            if ($reason !== $e->reason) {
                continue;
            }

            DB::table('ai_budget_counters')->where('scope', $scope)->where('period', $period)->increment('refusals');

            Log::warning('gocha.ai_pipeline.budget_reached', [
                'budget' => $reason,
                'feature' => $e->feature,
                'user_id' => $reason === AiRefusedException::USER_DAY ? $userId : null,
                'period' => $period,
                'correlation_id' => $correlationId,
            ]);

            // One person reaching their own daily budget is normal: no email.
            if ($reason !== AiRefusedException::USER_DAY
                && Cache::add('ai:budget:alerted:'.$scope.':'.$period, 1, now()->addDays(32))) {
                $this->alerts->send(
                    'ai-pipeline',
                    'ai-budget-'.$reason,
                    'AI budget reached: '.$reason.' ('.$scope.', '.$period.' UTC, limit '.$limit.' micro-dollars). Work that needs it stops until the period ends.',
                    'none',
                    $correlationId,
                );
            }
        }
    }

    private function spent(string $scope, string $period): int
    {
        return (int) DB::table('ai_budget_counters')->where('scope', $scope)->where('period', $period)->value('spent_micros');
    }

    private function limit(string $name): int
    {
        return max(0, (int) config('gocha.ai_pipeline.budgets.'.$name, 0));
    }
}
