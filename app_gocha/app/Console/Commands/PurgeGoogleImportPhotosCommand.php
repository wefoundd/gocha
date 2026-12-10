<?php

namespace App\Console\Commands;

use App\Models\BusinessListing;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * One-off cleanup for Google Places photos (PLAN decision 5, 1A-20 follow-up).
 *
 * Older builds downloaded Places photos into business-imports/ and, on save,
 * copied them byte-for-byte into business-logos/ or business-covers/. Those
 * copies use the same file name pattern as owner uploads, so the only reliable
 * signal is content: a listing logo/cover whose bytes match a file still in
 * business-imports/ came from Google. That is why the listing step runs first,
 * before the import files it compares against are deleted.
 */
class PurgeGoogleImportPhotosCommand extends Command
{
    protected $signature = 'gocha:purge-google-import-photos {--dry-run : List what would be removed without deleting anything}';

    protected $description = 'Clear listing logos/covers copied from Google Places photos and delete the orphaned business-imports/ files.';

    private const IMPORT_DIR = 'business-imports';

    private const PHOTO_COLUMNS = ['logo_photo_path', 'cover_photo_path'];

    public function handle(): int
    {
        $disk = Storage::disk('public');
        $dryRun = (bool) $this->option('dry-run');

        $importFiles = $disk->allFiles(self::IMPORT_DIR);
        $googleHashes = [];
        foreach ($importFiles as $path) {
            $googleHashes[md5((string) $disk->get($path))] = true;
        }

        $cleared = $googleHashes === [] ? 0 : $this->clearListingCopies($disk, $googleHashes, $dryRun);

        if (! $dryRun) {
            $disk->delete($importFiles);
            $disk->deleteDirectory(self::IMPORT_DIR);
        }

        $prefix = $dryRun ? 'dry_run ' : '';
        $this->info($prefix.'listing_photos_cleared='.$cleared);
        $this->info($prefix.'import_files_deleted='.count($importFiles));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, true>  $googleHashes
     */
    private function clearListingCopies(Filesystem $disk, array $googleHashes, bool $dryRun): int
    {
        $cleared = 0;

        BusinessListing::query()
            ->where(fn ($query) => $query->whereNotNull('logo_photo_path')->orWhereNotNull('cover_photo_path'))
            ->orderBy('id')
            ->chunkById(100, function ($listings) use ($disk, $googleHashes, $dryRun, &$cleared) {
                foreach ($listings as $listing) {
                    $updates = [];
                    foreach (self::PHOTO_COLUMNS as $column) {
                        $path = $listing->{$column};
                        if (! is_string($path) || $path === '' || ! $disk->exists($path)) {
                            continue;
                        }
                        if (! isset($googleHashes[md5((string) $disk->get($path))])) {
                            continue;
                        }

                        $this->line(sprintf('listing=%d slug=%s %s=%s', $listing->id, $listing->slug, $column, $path));
                        $cleared++;

                        if (! $dryRun) {
                            $disk->delete($path);
                            $updates[$column] = null;
                        }
                    }

                    if ($updates !== []) {
                        $listing->forceFill($updates)->save();
                    }
                }
            });

        return $cleared;
    }
}
