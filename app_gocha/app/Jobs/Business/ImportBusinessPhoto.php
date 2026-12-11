<?php

namespace App\Jobs\Business;

use App\Services\Business\BusinessPhotoService;
use App\Services\WebsiteReader\WebsiteReadException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Downloads one website image the owner picked as a business photo (3-07).
 * Carries the photo id only, so neither the queue nor failed_jobs holds a URL.
 * Runs on the website reader's own queue (`website-reader`, one worker
 * process): it makes an outbound request to an address taken from the web,
 * through SafeFetcher, and must not hold back push, broadcasts or transcription.
 */
class ImportBusinessPhoto implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** Below the queue's retry_after (90 s); one download has a 30 s deadline. */
    public int $timeout = 60;

    public function __construct(public int $photoId)
    {
        $this->onQueue(ReadBusinessWebsite::QUEUE);
    }

    public function handle(BusinessPhotoService $photos): void
    {
        $photos->runImport($this->photoId);
    }

    public function failed(?Throwable $e): void
    {
        app(BusinessPhotoService::class)->markFailed($this->photoId, WebsiteReadException::INTERNAL);
    }
}
