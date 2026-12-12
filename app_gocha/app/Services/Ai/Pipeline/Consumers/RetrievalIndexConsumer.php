<?php

namespace App\Services\Ai\Pipeline\Consumers;

use App\Services\Ai\Pipeline\AiPipelineConsumer;
use App\Services\Ai\Pipeline\AiPipelineRun;
use App\Services\Ai\Retrieval\RetrievalIndexer;

/**
 * Keeps the retrieval index of a conversation up to date after it changed
 * (4-03, docs/design/ai-retrieval.md). Listed in `gocha.ai_pipeline.consumers`
 * only while GOCHA_AI_RETRIEVAL_ENABLED is on, and it checks the flag again
 * itself. Priority normal: dropped when the `ai` queue is behind, and it runs
 * after Catch Up in the same job.
 */
class RetrievalIndexConsumer implements AiPipelineConsumer
{
    public function __construct(private RetrievalIndexer $indexer) {}

    public function handle(AiPipelineRun $run): void
    {
        if (! RetrievalIndexer::enabled()) {
            return;
        }

        $this->indexer->indexConversation($run);
    }
}
