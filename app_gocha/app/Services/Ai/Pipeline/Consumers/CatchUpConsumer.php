<?php

namespace App\Services\Ai\Pipeline\Consumers;

use App\Services\Ai\Pipeline\AiPipelineConsumer;
use App\Services\Ai\Pipeline\AiPipelineRun;
use App\Services\Ai\Pipeline\AiRefusedException;
use App\Services\CatchUp\CatchUpBriefGenerator;
use Illuminate\Support\Facades\Log;
use Exception;

/**
 * The pipeline's first consumer: refresh the Catch Up briefs of one
 * conversation right after it changed, instead of waiting for the sweep.
 * Same generator, prompt, validator and table as the sweep; the sweep still
 * runs and picks up anything left here.
 */
class CatchUpConsumer implements AiPipelineConsumer
{
    public function __construct(private CatchUpBriefGenerator $generator) {}

    public function handle(AiPipelineRun $run): void
    {
        $minRefresh = (int) config('gocha.ai_pipeline.catch_up.min_refresh_seconds', 120);

        foreach ($run->conversation->participantRows()->orderBy('id')->get() as $participant) {
            if (! $run->canCall()) {
                $run->leaveRest();

                return;
            }

            try {
                $outcome = $this->generator->refreshParticipant($participant, $run->correlationId, $minRefresh);
            } catch (AiRefusedException $e) {
                if ($e->stopsEveryone()) {
                    throw $e;
                }

                continue;
            } catch (Exception $e) {
                // A paid call was made (or tried): it counts against the job, but it is no
                // progress, so a run of failures queues no follow-up. The generator also
                // remembers the failure and skips this brief until a newer message arrives.
                $run->countCall();
                Log::warning('gocha.catch_up.brief_failed', [
                    'correlation_id' => $run->correlationId,
                    'user_id' => $participant->user_id,
                    'conversation_id' => $participant->conversation_id,
                    'error' => trim(preg_replace('/\s+/', ' ', $e->getMessage()) ?? ''),
                ]);

                continue;
            }

            if ($outcome === CatchUpBriefGenerator::WRITTEN) {
                $run->countCall();
                $run->madeProgress();
            } elseif ($outcome === CatchUpBriefGenerator::TOO_SOON) {
                $run->deferFor($minRefresh);
            }
        }
    }
}
