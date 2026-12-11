<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Services\Ai\AiCircuitBreaker;
use App\Services\Ai\Pipeline\AiBudget;
use App\Services\Ai\Pipeline\AiFeature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActsAsAdmin;
use Tests\Support\InteractsWithAiPipeline;
use Tests\TestCase;

/** The AI cost page (4-01): admin role only, read-only, one audited action behind a password re-check. */
class AdminAiCostTest extends TestCase
{
    use ActsAsAdmin, InteractsWithAiPipeline, RefreshDatabase;

    public function test_admin_sees_usage_budgets_breaker_and_queue(): void
    {
        $this->enableAiPipeline();
        $budget = app(AiBudget::class);
        $budget->settle($budget->reserve(AiFeature::CATCH_UP, 7, null, 'cheap', 'gpt-4o-mini', 'c'), 1_000_000, 0);

        $this->signInAdmin($this->makeAdmin());

        $this->adminGet('/admin/ai')
            ->assertOk()
            ->assertSee('AI costs')
            ->assertSee('catch_up')
            // 1 000 000 input tokens of gpt-4o-mini = 150 000 micro-dollars.
            ->assertSee('$0.1500')
            ->assertSee('closed')
            ->assertSee('Global, today')
            ->assertDontSee('Reset breaker');
    }

    public function test_support_cannot_open_the_page_or_reset_the_breaker(): void
    {
        $this->enableAiPipeline();
        $this->tripBreaker();
        $this->signInAdmin($this->makeAdmin('support'));

        $this->adminGet('/admin/ai')->assertForbidden();
        $this->adminPost('/admin/ai/breaker/reset', ['current_password' => self::ADMIN_PASSWORD])->assertForbidden();

        $this->assertSame(AiCircuitBreaker::OPEN, app(AiCircuitBreaker::class)->status()['state']);
    }

    public function test_reset_needs_the_admins_password_and_is_audited(): void
    {
        $this->enableAiPipeline();
        $this->tripBreaker();
        $admin = $this->makeAdmin();
        $this->signInAdmin($admin);

        $this->adminGet('/admin/ai')->assertOk()->assertSee('Reset breaker')->assertSee('error_rate');

        $this->adminPost('/admin/ai/breaker/reset')->assertRedirect();
        $this->assertAdminErrors('current_password');
        $this->adminPost('/admin/ai/breaker/reset', ['current_password' => 'not my password'])->assertRedirect('/admin/ai');
        $this->assertAdminErrors('current_password');
        $this->assertSame(AiCircuitBreaker::OPEN, app(AiCircuitBreaker::class)->status()['state']);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'ai.breaker_reset_refused')->count());
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'ai.breaker_reset')->count());

        $this->adminPost('/admin/ai/breaker/reset', ['current_password' => self::ADMIN_PASSWORD])->assertRedirect('/admin/ai');

        $this->assertSame(AiCircuitBreaker::CLOSED, app(AiCircuitBreaker::class)->status()['state']);
        $row = AdminAuditLog::query()->where('action', 'ai.breaker_reset')->sole();
        $this->assertSame($admin->id, $row->admin_account_id);
        $this->assertSame('ai_breaker', $row->target_type);
        $this->assertSame('open', $row->before['state']);
        $this->assertSame('error_rate', $row->before['reason']);
        $this->assertSame('closed', $row->after['state']);
        $this->assertStringNotContainsString(self::ADMIN_PASSWORD, json_encode([$row->before, $row->after]));
    }

    public function test_signed_out_visitors_are_sent_to_sign_in(): void
    {
        $this->get('/admin/ai')->assertRedirect('/admin/login');
    }

    private function tripBreaker(): void
    {
        $breaker = app(AiCircuitBreaker::class);
        for ($i = 0; $i < (int) config('gocha.ai_pipeline.breaker.min_calls'); $i++) {
            $breaker->recordFailure();
        }
    }
}
