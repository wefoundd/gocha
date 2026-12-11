<?php

namespace App\Services\Ai\Pipeline;

/**
 * One AI feature fed by the pipeline (docs/design/ai-pipeline.md section 10).
 * Registered in `gocha.ai_pipeline.consumers` under its feature name.
 *
 * Rules for an implementation:
 * - every model call goes through AiGate::run (never MeteredOpenAiClient directly);
 * - ask $run->canCall() before each paid call and call $run->leaveRest() when it says no;
 * - be safe to run twice for the same messages (jobs can repeat).
 */
interface AiPipelineConsumer
{
    public function handle(AiPipelineRun $run): void;
}
