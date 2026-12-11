<?php

namespace App\Services\Ai\Pipeline;

use App\Models\User;
use App\Services\Ai\AiCircuitBreaker;
use App\Services\Ai\OpenAiCallResult;
use App\Services\Ai\OpenAiCircuitOpenException;
use App\Services\Ai\OpenAiHttpException;
use App\Services\Ai\OpenAiNotSentException;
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
     * The size the budget estimate is taken for: the prompt's UTF-8 bytes as
     * the client will send them (an upper bound on its tokens, framing included).
     *
     * @param  array<int, array{role: string, content: string}>  $messages
     */
    public static function promptBytes(array $messages): int
    {
        return strlen((string) json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * @param  User  $user  the person the work is for; their consent and daily budget apply
     * @param  Closure(AiReservation): OpenAiCallResult  $call  makes exactly one tiered call
     * @param  int  $promptBytes  self::promptBytes() of the prompt $call sends; the estimate
     *                            covers it and the client refuses anything bigger
     *
     * @throws AiRefusedException when the work may not run (nothing was sent or spent)
     */
    public function run(string $feature, User $user, Closure $call, ?int $conversationId = null, string $correlationId = '', int $promptBytes = 0): OpenAiCallResult
    {
        if (! $this->enabled() || ! AiFeature::exists($feature)) {
            throw $this->refuse(AiRefusedException::DISABLED, $feature, $user, $correlationId);
        }
        if (! $this->consent->canTrigger($user, $feature)) {
            throw $this->refuse(AiRefusedException::CONSENT, $feature, $user, $correlationId);
        }
        if ($this->breaker->blocked()) {
            throw $this->refuse(AiRefusedException::BREAKER_OPEN, $feature, $user, $correlationId);
        }

        // Close to the daily limit everything drops to the cheap tier.
        $tier = $this->budget->saverMode() ? AiModelTiers::CHEAP : AiModelTiers::normalize(AiFeature::tier($feature));
        $model = AiModelTiers::model($tier);

        // Logged and counted inside AiBudget when a budget says no.
        $reservation = $this->budget->reserve($feature, (int) $user->id, $conversationId, $tier, $model, $correlationId, $promptBytes);

        $started = microtime(true);
        try {
            $result = $call($reservation);
        } catch (OpenAiCircuitOpenException $e) {
            // The breaker refused inside the client: no request left the server.
            $this->budget->release($reservation);

            throw $this->refuse(AiRefusedException::BREAKER_OPEN, $feature, $user, $correlationId);
        } catch (OpenAiNotSentException $e) {
            // Stopped before sending (no key, prompt over its reservation): nothing was billed.
            $this->budget->release($reservation);

            throw $e;
        } catch (OpenAiHttpException $e) {
            if ($e->isRejectedRequest()) {
                // A 4xx other than 408/429 is refused before any work: OpenAI bills nothing.
                $this->budget->release($reservation);
            } else {
                // Timeout, overload or outage: it may have been billed, so the estimate stays spent.
                $this->budget->fail($reservation, (int) round((microtime(true) - $started) * 1000));
            }

            throw $e;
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
