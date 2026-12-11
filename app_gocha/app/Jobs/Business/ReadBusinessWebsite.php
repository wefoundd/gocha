<?php

namespace App\Jobs\Business;

use App\Services\WebsiteReader\BusinessWebsiteReadService;
use App\Services\WebsiteReader\WebsiteReadException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Reads one business website (3-04). Carries the read id only, so neither
 * the queue nor failed_jobs ever holds a URL's content. Errors end as a
 * reason code on the row inside the service; the job does not retry.
 */
class ReadBusinessWebsite implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** Below the queue's retry_after (90 s, config/queue.php) so it never runs twice. */
    public int $timeout = 85;

    public function __construct(public int $readId) {}

    public function handle(BusinessWebsiteReadService $reads): void
    {
        $reads->run($this->readId);
    }

    public function failed(?Throwable $e): void
    {
        app(BusinessWebsiteReadService::class)->markFailed($this->readId, WebsiteReadException::INTERNAL);
    }
}
