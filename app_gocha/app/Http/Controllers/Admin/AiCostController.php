<?php

namespace App\Http\Controllers\Admin;

use App\Admin\AdminAudit;
use App\Admin\AdminAuthService;
use App\Admin\AdminPermission;
use App\Models\AiBudgetCounter;
use App\Models\AiUsageLedger;
use App\Services\Ai\AiCircuitBreaker;
use App\Services\Ai\Pipeline\AiBudget;
use App\Services\Ai\Pipeline\AiModelTiers;
use App\Services\Ai\Pipeline\AiPipeline;
use App\Services\Ai\Retrieval\VectorStore;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

/**
 * AI cost page (4-01, docs/design/ai-pipeline.md section 9). Read-only: usage
 * and cost by day and feature, what is left of each budget, the circuit
 * breaker and the queue. Its one action closes the breaker and is audited.
 * Shows ids, counts and money only: the ledger holds no chat text.
 */
class AiCostController extends AdminController
{
    private const DAYS = 14;

    public function index(Request $request, AiBudget $budget, AiCircuitBreaker $breaker, AiPipeline $pipeline): View
    {
        $admin = $this->admin($request);
        $today = now()->utc()->format('Y-m-d');
        $from = now()->utc()->subDays(self::DAYS - 1)->format('Y-m-d');

        $usage = AiUsageLedger::query()
            ->where('day', '>=', $from)
            ->where('status', '!=', AiUsageLedger::RELEASED)
            ->groupBy('day', 'feature')
            ->orderByDesc('day')
            ->orderBy('feature')
            ->get([
                'day',
                'feature',
                DB::raw('COUNT(*) as calls'),
                DB::raw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed"),
                DB::raw('SUM(input_tokens) as input_tokens'),
                DB::raw('SUM(output_tokens) as output_tokens'),
                DB::raw('SUM(cost_micros) as cost_micros'),
            ]);

        $topUsers = AiBudgetCounter::query()
            ->where('period', $today)
            ->where('scope', 'like', 'user:%')
            ->orderByDesc('spent_micros')
            ->limit(10)
            ->get();

        $queues = [];
        foreach ([$pipeline->queueName(), 'default', 'website-reader', 'business-extraction'] as $queue) {
            $queues[$queue] = $pipeline->queueDepth($queue);
        }

        return view('admin.ai.index', [
            'enabled' => $pipeline->enabled(),
            'queueDriver' => (string) config('queue.connections.'.config('queue.default').'.driver'),
            'eventDriven' => $pipeline->enabled() && ! $pipeline->queueRunsInRequest(),
            'aiQueue' => $pipeline->queueName(),
            'queues' => $queues,
            'softDepth' => (int) config('gocha.ai_pipeline.backpressure.soft_depth'),
            'hardDepth' => (int) config('gocha.ai_pipeline.backpressure.hard_depth'),
            'lastRun' => $pipeline->lastRun(),
            'breaker' => $breaker->status(),
            'headroom' => $budget->headroom(),
            'userDailyLimit' => $budget->userDailyLimit(),
            'usage' => $usage,
            'topUsers' => $topUsers,
            'days' => self::DAYS,
            'tiers' => (array) config('gocha.ai_pipeline.tiers'),
            'canManage' => $admin->allows(AdminPermission::AI_MANAGE),
            'retrieval' => $this->retrieval($today),
        ]);
    }

    /**
     * The retrieval index (4-03, docs/design/ai-retrieval.md): size and what
     * embeddings cost today. Counts and money only. Null until its tables exist.
     *
     * @return array<string, mixed>|null
     */
    private function retrieval(string $today): ?array
    {
        if (! Schema::hasTable('ai_retrieval_chunks')) {
            return null;
        }

        $embeddings = AiUsageLedger::query()
            ->where('day', $today)
            ->where('tier', AiModelTiers::EMBEDDING)
            ->where('status', '!=', AiUsageLedger::RELEASED)
            ->first([DB::raw('COUNT(*) as calls'), DB::raw('COALESCE(SUM(input_tokens), 0) as tokens'), DB::raw('COALESCE(SUM(cost_micros), 0) as cost_micros')]);

        return [
            'enabled' => (bool) config('gocha.ai_retrieval.enabled'),
            'store' => app(VectorStore::class)->name(),
            'model' => AiModelTiers::embeddingModel(),
            'dimensions' => (int) config('gocha.ai_retrieval.dimensions'),
            'chunks' => DB::table('ai_retrieval_chunks')->count(),
            'conversations' => DB::table('ai_retrieval_cursors')->count(),
            'waiting' => DB::table('ai_retrieval_dirty')->count(),
            'callsToday' => (int) ($embeddings->calls ?? 0),
            'tokensToday' => (int) ($embeddings->tokens ?? 0),
            'costTodayMicros' => (int) ($embeddings->cost_micros ?? 0),
        ];
    }

    /**
     * Close the breaker by hand. Asks for the acting admin's own password again
     * (the 3-17 step-up: throttled by `admin-reauth`, the session is signed out
     * after admin.reauth.max_failures wrong entries), and is audited.
     */
    public function resetBreaker(Request $request, AiCircuitBreaker $breaker, AdminAudit $audit, AdminAuthService $auth): RedirectResponse
    {
        $data = $request->validate(['current_password' => ['required', 'string', 'max:1024']]);
        $me = $this->admin($request);

        if (! Hash::check($data['current_password'], (string) $me->password)) {
            if ($auth->registerReauthFailure($request, $me, 'ai.breaker_reset_refused', 'wrong_current_password')) {
                return redirect()->route('admin.login')->withErrors(['email' => AccountController::SIGNED_OUT]);
            }

            return redirect()->route('admin.ai')->withErrors(['current_password' => 'Your password is not right.']);
        }
        $auth->clearReauthFailures($request);

        $before = $breaker->reset();
        $after = $breaker->status();

        $audit->record(
            'ai.breaker_reset',
            ['ai_breaker', 'openai'],
            ['state' => $before['state'], 'reason' => $before['reason'], 'trips' => $before['trips']],
            ['state' => $after['state']],
        );

        return redirect()->route('admin.ai')->with('admin_notice', 'Circuit breaker closed. It opens again by itself if calls keep failing.');
    }
}
