<?php

namespace App\Jobs\Ai;

use App\Services\Business\Assistant\BusinessAssistant;
use App\Services\Business\Assistant\BusinessAssistantResponder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * One business-assistant answer for one business chat (4-10,
 * docs/design/ai-pipeline.md section 19). Carries the conversation id only:
 * the messages, the profile and the catalog are read when it runs, so the
 * queue and failed_jobs never hold chat text. Queued delayed by
 * BusinessAssistant (the debounce window), on the `ai` queue and its worker.
 * One try: a failure sends nothing, and the owner answers as usual.
 */
class AnswerBusinessCustomer implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** Below the queue's retry_after (90 s, config/queue.php) so it never runs twice. */
    public int $timeout = 85;

    public function __construct(public int $conversationId)
    {
        $this->onQueue((string) config('gocha.ai_pipeline.queue', 'ai'));
    }

    public function handle(BusinessAssistantResponder $responder): void
    {
        // A message that arrives while this runs opens the next window.
        Cache::forget(BusinessAssistant::pendingKey($this->conversationId));

        $responder->respond($this->conversationId);
    }
}
