<?php

namespace App\Jobs\Ai;

use App\Services\Ai\Pipeline\AiPipeline;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * AI work for one conversation after new messages (4-01,
 * docs/design/ai-pipeline.md). Carries the conversation id only: messages are
 * read from the database when the job runs, so neither the queue nor
 * failed_jobs ever holds chat text. Queued delayed by AiPipeline::arm, at most
 * one pending per conversation.
 *
 * Runs on its own queue, `ai`, with its own worker, so model calls never hold
 * back push and broadcasts on the default queue. One try: what a failed job
 * left is picked up by the next message or by the Catch Up sweep.
 */
class ProcessConversationAi implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** Below the queue's retry_after (90 s, config/queue.php) so it never runs twice. */
    public int $timeout = 85;

    public function __construct(public int $conversationId)
    {
        $this->onQueue((string) config('gocha.ai_pipeline.queue', 'ai'));
    }

    public function handle(AiPipeline $pipeline): void
    {
        $pipeline->process($this->conversationId);
    }
}
