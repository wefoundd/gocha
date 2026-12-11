<?php

namespace App\Services\Ai\Pipeline;

use App\Models\User;
use App\Services\Ai\AiCircuitBreaker;
use App\Services\Ai\OpenAiCallResult;
use App\Services\Ai\OpenAiCircuitOpenException;
use App\Services\Ai\OpenAiUnusableAnswerException;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The single choke point of the AI pipeline (docs/design/ai-pipeline.md
 * section 4). Every paid call of a pipeline feature runs inside run(), which
 * checks, in this order: the kill switch, consent, the circuit breaker and
 * the budgets. Only then is the model chosen and the call made, and the
 * ledger is corrected to the real cost afterwards.
 */
class AiGate
{
    public function __construct(
        private AiConsent $consent,
        private AiCircuitBreaker $breaker,
        private AiBudget $budget,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('gocha.ai_pipeline.enabled');
    }

    /**
     * @param  User  $user  the person the work is for; their consent and daily budget apply
     * @param  Closure(AiReservation): OpenAiCallResult  $call  makes exactly one tiered call
     *
     * @throws AiRefusedException when the work may not run (nothing was sent or spent)
     */
    public function run(string $feature, User $user, Closure $call, ?int $conversationId = null, string $correlationId = ''): OpenAiCallResult
    {
        if (! $this->enabled() || ! AiFeature::exists($feature)) {
            throw $this->refuse(AiRefusedException::DISABLED, $feature, $user, $correlationId);
        }
        if (! $this->consent->allows($user)) {
            throw $this->refuse(AiRefusedException::CONSENT, $feature, $user, $correlationId);
        }
        if ($this->breaker->blocked()) {
            throw $this->refuse(AiRefusedException::BREAKER_OPEN, $feature, $user, $correlationId);
        }

        // Close to the daily limit everything drops to the cheap tier.
        $tier = $this->budget->saverMode() ? AiModelTiers::CHEAP : AiModelTiers::normalize(AiFeature::tier($feature));
        $model = AiModelTiers::model($tier);

        // Logged and counted inside AiBudget when a budget says no.
        $reservation = $this->budget->reserve($feature, (int) $user->id, $conversationId, $tier, $model, $correlationId);

        $started = microtime(true);
        try {
            $result = $call($reservation);
        } catch (OpenAiCircuitOpenException $e) {
            // The breaker refused inside the client: no request left the server.
            $this->budget->release($reservation);

            throw $this->refuse(AiRefusedException::BREAKER_OPEN, $feature, $user, $correlationId);
        } catch (OpenAiUnusableAnswerException $e) {
            // Answered and billed, but not usable: record what it really cost.
            $this->budget->settle($reservation, $e->result->inputTokens, $e->result->outputTokens, $e->result->latencyMs);

            throw $e;
        } catch (Throwable $e) {
            $this->budget->fail($reservation, (int) round((microtime(true) - $started) * 1000));

            throw $e;
        }

        $cost = $this->budget->settle($reservation, $result->inputTokens, $result->outputTokens, $result->latencyMs);

        Log::info('gocha.ai_pipeline.call', [
            'feature' => $feature,
            'tier' => $tier,
            'model' => $result->model,
            'user_id' => (int) $user->id,
            'cost_micros' => $cost,
            'correlation_id' => $correlationId,
        ]);

        return $result;
    }

    private function refuse(string $reason, string $feature, User $user, string $correlationId): AiRefusedException
    {
        Log::info('gocha.ai_pipeline.refused', [
            'reason' => $reason,
            'feature' => $feature,
            'user_id' => (int) $user->id,
            'correlation_id' => $correlationId,
        ]);

        return new AiRefusedException($reason, $feature);
    }
}
