<?php

namespace App\Services\Ai\Pipeline;

use App\Models\User;
use App\Services\Ai\AiCircuitBreaker;
use App\Services\Ai\OpenAiCallResult;
use App\Services\Ai\OpenAiCircuitOpenException;
use App\Services\Ai\OpenAiHttpException;
use App\Services\Ai\OpenAiNotSentException;
use App\Services\Ai\OpenAiUnusableAnswerException;
use App\Services\Ai\Tools\ToolSideEffectGuard;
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
        return $this->guarded($feature, $user, $call, $conversationId, $correlationId, $promptBytes, null);
    }

    /**
     * The same gate for one embeddings call (4-03, docs/design/ai-retrieval.md):
     * kill switch, consent, breaker and budgets, in that order, and a ledger
     * row. The only difference is the model: the embedding model from
     * `gocha.ai_retrieval.embedding_model` under the tier name `embedding`,
     * priced from the same table (a missing price is charged at default_price).
     * $call must use the client's embeddingsFor(), which refuses any other reservation.
     *
     * @param  Closure(AiReservation): OpenAiCallResult  $call  makes exactly one embeddings call
     * @param  int  $inputBytes  self::inputBytes() of the texts $call sends
     *
     * @throws AiRefusedException when the work may not run (nothing was sent or spent)
     */
    public function runEmbedding(string $feature, User $user, Closure $call, ?int $conversationId = null, string $correlationId = '', int $inputBytes = 0): OpenAiCallResult
    {
        return $this->guarded($feature, $user, $call, $conversationId, $correlationId, $inputBytes, AiModelTiers::embeddingModel());
    }

    /**
     * The size an embeddings estimate is taken for: the UTF-8 bytes of the
     * texts as sent, an upper bound on their tokens.
     *
     * @param  list<string>  $inputs
     */
    public static function inputBytes(array $inputs): int
    {
        return strlen((string) json_encode(array_values($inputs), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function guarded(string $feature, User $user, Closure $call, ?int $conversationId, string $correlationId, int $promptBytes, ?string $embeddingModel): OpenAiCallResult
    {
        if (! $this->enabled() || ! AiFeature::exists($feature)) {
            throw $this->refuse(AiRefusedException::DISABLED, $feature, $user, $correlationId);
        }
        if (! $this->consent->canTrigger($user, $feature)) {
            throw $this->refuse(AiRefusedException::CONSENT, $feature, $user, $correlationId);
        }
        if (ToolSideEffectGuard::bookkeeping(fn () => $this->breaker->blocked())) {
            throw $this->refuse(AiRefusedException::BREAKER_OPEN, $feature, $user, $correlationId);
        }

        if ($embeddingModel !== null) {
            // One embedding model whatever the load: there is no cheaper tier to drop to.
            $tier = AiModelTiers::EMBEDDING;
            $model = $embeddingModel;
        } else {
            // Close to the daily limit everything drops to the cheap tier.
            $tier = ToolSideEffectGuard::bookkeeping(fn () => $this->budget->saverMode()) ? AiModelTiers::CHEAP : AiModelTiers::normalize(AiFeature::tier($feature));
            $model = AiModelTiers::model($tier);
        }

        // Logged and counted inside AiBudget when a budget says no.
        // The ledger and the budget counters are written through the guard's bookkeeping
        // helper: a paid lookup inside an AI tool (4-04) may write them, the tool may not.
        $reservation = ToolSideEffectGuard::bookkeeping(fn () => $this->budget->reserve($feature, (int) $user->id, $conversationId, $tier, $model, $correlationId, $promptBytes));

        $started = microtime(true);
        try {
            $result = $call($reservation);
        } catch (OpenAiCircuitOpenException $e) {
            // The breaker refused inside the client: no request left the server.
            ToolSideEffectGuard::bookkeeping(fn () => $this->budget->release($reservation));

            throw $this->refuse(AiRefusedException::BREAKER_OPEN, $feature, $user, $correlationId);
        } catch (OpenAiNotSentException $e) {
            // Stopped before sending (no key, prompt over its reservation): nothing was billed.
            ToolSideEffectGuard::bookkeeping(fn () => $this->budget->release($reservation));

            throw $e;
        } catch (OpenAiHttpException $e) {
            if ($e->isRejectedRequest()) {
                // A 4xx other than 408/429 is refused before any work: OpenAI bills nothing.
                ToolSideEffectGuard::bookkeeping(fn () => $this->budget->release($reservation));
            } else {
                // Timeout, overload or outage: it may have been billed, so the estimate stays spent.
                ToolSideEffectGuard::bookkeeping(fn () => $this->budget->fail($reservation, (int) round((microtime(true) - $started) * 1000)));
            }

            throw $e;
        } catch (OpenAiUnusableAnswerException $e) {
            // Answered and billed, but not usable: record what it really cost.
            ToolSideEffectGuard::bookkeeping(fn () => $this->budget->settle($reservation, $e->result->inputTokens, $e->result->outputTokens, $e->result->latencyMs));

            throw $e;
        } catch (Throwable $e) {
            ToolSideEffectGuard::bookkeeping(fn () => $this->budget->fail($reservation, (int) round((microtime(true) - $started) * 1000)));

            throw $e;
        }

        $cost = ToolSideEffectGuard::bookkeeping(fn () => $this->budget->settle($reservation, $result->inputTokens, $result->outputTokens, $result->latencyMs));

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
