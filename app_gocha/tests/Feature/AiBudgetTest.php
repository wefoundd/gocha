<?php

namespace Tests\Feature;

use App\Models\AiBudgetCounter;
use App\Models\AiUsageLedger;
use App\Models\User;
use App\Services\Ai\OpenAiCallResult;
use App\Services\Ai\Pipeline\AiBudget;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Pipeline\AiGate;
use App\Services\Ai\Pipeline\AiModelTiers;
use App\Services\Ai\Pipeline\AiRefusedException;
use App\Services\Ai\Pipeline\AiReservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\InteractsWithAiPipeline;
use Tests\TestCase;

/**
 * AI budgets (4-01, docs/design/ai-pipeline.md section 5): per user, per
 * feature and global, in integer micro-dollars. The same rules under real
 * concurrency are in AiBudgetConcurrencyTest (MariaDB).
 */
class AiBudgetTest extends TestCase
{
    use InteractsWithAiPipeline, RefreshDatabase;

    private const ESTIMATE = 800;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableAiPipeline([
            'features.catch_up.estimate_micros' => self::ESTIMATE,
            'features.catch_up.ceiling_percent' => 100,
        ]);
    }

    public function test_a_user_stops_at_their_daily_budget_and_others_are_not_affected(): void
    {
        config(['gocha.ai_pipeline.budgets.user_daily_micros' => 2 * self::ESTIMATE]);
        $budget = app(AiBudget::class);

        $this->reserve(1);
        $this->reserve(1);
        $this->assertRefused(AiRefusedException::USER_DAY, fn () => $this->reserve(1));
        $this->reserve(2);

        $day = now()->utc()->format('Y-m-d');
        $this->assertSame(2 * self::ESTIMATE, $this->spent('user:1', $day));
        // The refused call left nothing behind on the shared budgets.
        $this->assertSame(3 * self::ESTIMATE, $this->spent('global', $day));
        $this->assertSame(3 * self::ESTIMATE, $this->spent('global', now()->utc()->format('Y-m')));
        $this->assertSame(3 * self::ESTIMATE, $this->spent('feature:catch_up', $day));
        $this->assertSame(3, AiUsageLedger::query()->count());
        $this->assertSame(1, (int) AiBudgetCounter::query()->where('scope', 'user:1')->value('refusals'));
        $this->assertSame(0, (int) AiBudgetCounter::query()->where('scope', 'global')->where('period', $day)->value('refusals'));
    }

    public function test_the_global_daily_and_monthly_budgets_stop_everyone(): void
    {
        config(['gocha.ai_pipeline.budgets.global_daily_micros' => 2 * self::ESTIMATE]);
        $this->reserve(1);
        $this->reserve(2);
        $this->assertRefused(AiRefusedException::GLOBAL_DAY, fn () => $this->reserve(3));

        // A new day, but the month is spent.
        $this->travel(1)->days();
        config([
            'gocha.ai_pipeline.budgets.global_daily_micros' => 100 * self::ESTIMATE,
            'gocha.ai_pipeline.budgets.global_monthly_micros' => 2 * self::ESTIMATE,
        ]);
        if (now()->utc()->format('Y-m') === now()->utc()->subDay()->format('Y-m')) {
            $refused = $this->assertRefused(AiRefusedException::GLOBAL_MONTH, fn () => $this->reserve(3));
            $this->assertTrue($refused->stopsEveryone());
        }
    }

    public function test_a_feature_has_its_own_budget_and_its_ceiling_of_the_global_one(): void
    {
        config(['gocha.ai_pipeline.features.catch_up.daily_micros' => self::ESTIMATE]);
        $this->reserve(1);
        $this->assertRefused(AiRefusedException::FEATURE_DAY, fn () => $this->reserve(2));
        // Another feature still has room.
        $this->reserve(2, AiFeature::ASSISTANT_CHAT);

        // Low priority work may only spend into 80% of the global budget.
        $estimate = AiFeature::estimateMicros(AiFeature::SUGGESTED_REPLIES);
        $spentSoFar = $this->spent('global', now()->utc()->format('Y-m-d'));
        config(['gocha.ai_pipeline.budgets.global_daily_micros' => intdiv(($spentSoFar + $estimate) * 100, 80) - 1]);
        $this->assertRefused(AiRefusedException::GLOBAL_DAY, fn () => $this->reserve(3, AiFeature::SUGGESTED_REPLIES));
        // The interactive feature can use all of it.
        $this->reserve(3, AiFeature::ASSISTANT_CHAT);
    }

    public function test_the_estimate_is_corrected_to_the_real_cost_and_refunded_when_nothing_was_sent(): void
    {
        $budget = app(AiBudget::class);
        $day = now()->utc()->format('Y-m-d');

        $settled = $this->reserve(1);
        // 1000 input at 150 per 1000 + 100 output at 600 per 1000 = 210.
        $this->assertSame(210, $budget->settle($settled, 1000, 100, 420));
        $this->assertSame(210, $this->spent('user:1', $day));
        $this->assertSame(210, $this->spent('global', $day));
        // Settling twice changes nothing.
        $budget->settle($settled, 99999, 99999);
        $this->assertSame(210, $this->spent('global', $day));

        $released = $this->reserve(1);
        $budget->release($released);
        $this->assertSame(210, $this->spent('user:1', $day));
        $this->assertSame(1, (int) AiBudgetCounter::query()->where('scope', 'user:1')->value('calls'));

        $failed = $this->reserve(1);
        $budget->fail($failed);
        $this->assertSame(210 + self::ESTIMATE, $this->spent('user:1', $day));

        // A call that cost more than estimated is charged in full.
        $big = $this->reserve(1);
        $budget->settle($big, 10_000, 1_000);
        $this->assertSame(210 + self::ESTIMATE + 2100, $this->spent('feature:catch_up', $day));

        $this->assertEquals(
            ['settled' => 2, 'released' => 1, 'failed' => 1],
            AiUsageLedger::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all(),
        );
    }

    public function test_cost_is_integer_micro_units_rounded_up(): void
    {
        $this->assertSame(1 + 1, AiModelTiers::costMicros('gpt-4o-mini', 1, 1));
        $this->assertSame(0, AiModelTiers::costMicros('gpt-4o-mini', 0, 0));
        $this->assertSame(150 + 600, AiModelTiers::costMicros('gpt-4o-mini', 1000, 1000));
        $this->assertSame(5 + 15, AiModelTiers::costMicros('a-model-with-no-price', 1, 1));
    }

    public function test_close_to_the_daily_limit_every_call_drops_to_the_cheap_tier(): void
    {
        config([
            'gocha.ai_pipeline.features.catch_up.tier' => 'premium',
            'gocha.ai_pipeline.tiers.premium' => 'gpt-test-premium',
            // Priced like the cheap model, so the estimate stays the configured one.
            'gocha.ai_pipeline.prices.gpt-test-premium' => [150, 600],
            'gocha.ai_pipeline.budgets.global_daily_micros' => 10 * self::ESTIMATE,
        ]);
        $user = User::factory()->aiEnabled()->create();
        $gate = app(AiGate::class);
        $tiers = [];
        $call = function (AiReservation $reservation) use (&$tiers) {
            $tiers[] = $reservation->tier.':'.$reservation->model;

            // Costs exactly the estimate, so the counters move by 10% a call.
            throw new RuntimeException('provider down');
        };

        for ($i = 0; $i < 9; $i++) {
            try {
                $gate->run(AiFeature::CATCH_UP, $user, $call);
            } catch (RuntimeException $e) {
                $this->assertSame('provider down', $e->getMessage());
            }
        }

        $this->assertSame(array_fill(0, 8, 'premium:gpt-test-premium'), array_slice($tiers, 0, 8));
        $this->assertSame('cheap:gpt-4o-mini', $tiers[8]);
    }

    public function test_the_gate_keeps_the_estimate_when_a_sent_call_fails_and_records_real_usage_when_it_works(): void
    {
        $user = User::factory()->aiEnabled()->create();
        $gate = app(AiGate::class);

        $gate->run(AiFeature::CATCH_UP, $user, fn (AiReservation $r) => new OpenAiCallResult(['ok' => true], $r->model, 2000, 0, 5));
        $this->assertDatabaseHas('ai_usage_ledger', ['status' => 'settled', 'cost_micros' => 300, 'user_id' => $user->id]);

        try {
            $gate->run(AiFeature::CATCH_UP, $user, fn () => throw new RuntimeException('timeout'));
        } catch (RuntimeException) {
        }
        $this->assertDatabaseHas('ai_usage_ledger', ['status' => 'failed', 'cost_micros' => self::ESTIMATE]);
        $this->assertSame(300 + self::ESTIMATE, $this->spent('user:'.$user->id, now()->utc()->format('Y-m-d')));
    }

    private function reserve(int $userId, string $feature = AiFeature::CATCH_UP): AiReservation
    {
        return app(AiBudget::class)->reserve($feature, $userId, null, 'cheap', 'gpt-4o-mini', 'test');
    }

    private function assertRefused(string $reason, callable $work): AiRefusedException
    {
        try {
            $work();
        } catch (AiRefusedException $e) {
            $this->assertSame($reason, $e->reason);

            return $e;
        }

        $this->fail('Expected a refusal: '.$reason);
    }

    private function spent(string $scope, string $period): int
    {
        return (int) AiBudgetCounter::query()->where('scope', $scope)->where('period', $period)->value('spent_micros');
    }
}
