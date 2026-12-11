<?php

namespace App\Jobs\Business;

use App\Services\Business\Extraction\BusinessDraftService;
use App\Services\Business\Extraction\ExtractionException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * One stage of an AI business draft run (3-05): `website` or `uploads`, one
 * OpenAI call. Carries the draft id and the stage name only, so neither the
 * queue nor failed_jobs ever holds website text, files or model output.
 *
 * Own queue, `business-extraction`, served by the gocha-website-reader
 * supervisor program (one process, scripts/server/provision-runtime.sh), so
 * slow model calls never hold back push, broadcasts or transcription.
 */
class ExtractBusinessDraft implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const QUEUE = 'business-extraction';

    public int $tries = 1;

    /** Below the queue's retry_after (90 s, config/queue.php) so a call is never paid for twice. */
    public int $timeout = 85;

    public function __construct(public int $draftId, public string $stage)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(BusinessDraftService $drafts): void
    {
        $drafts->runStage($this->draftId, $this->stage);
    }

    public function failed(?Throwable $e): void
    {
        app(BusinessDraftService::class)->markFailed($this->draftId, ExtractionException::INTERNAL);
    }
}
