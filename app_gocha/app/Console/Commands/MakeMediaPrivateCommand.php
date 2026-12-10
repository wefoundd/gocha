<?php

namespace App\Console\Commands;

use App\Services\Media\PrivateMedia;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;

/**
 * Moves chat media, offer images and verification documents uploaded before
 * 1A-16 from the public disk to the private disk. Runbook: docs/ops/private-media.md.
 *
 * Two separate steps, both idempotent and safe to stop and rerun:
 *   1. default: copy every public file to the private disk and verify it by
 *      hash. The public copy stays, so old /storage URLs held by shipped
 *      clients keep working.
 *   2. --delete-public: delete a public file only when its private copy exists
 *      and has the same hash. Files that are not copied yet are kept and listed.
 *
 * Stored paths are relative and the same on both disks, so no database row changes.
 */
class MakeMediaPrivateCommand extends Command
{
    protected $signature = 'gocha:media-make-private
        {--dry-run : Report what would happen without writing or deleting anything}
        {--delete-public : Delete public copies that have a verified private copy (run after the copy step)}';

    protected $description = 'Copy chat media and verification documents to the private disk; optionally delete the old public copies.';

    private const TEMP_SUFFIX = '.copying';

    public function handle(PrivateMedia $media): int
    {
        $public = $media->legacyDisk();
        $private = $media->disk();
        $dryRun = (bool) $this->option('dry-run');
        $prefix = $dryRun ? 'dry_run ' : '';

        $files = [];
        foreach (PrivateMedia::MIGRATED_DIRECTORIES as $directory) {
            foreach ($public->allFiles($directory) as $path) {
                $files[] = $path;
            }
        }

        if ($this->option('delete-public')) {
            return $this->deletePublic($public, $private, $files, $dryRun, $prefix);
        }

        return $this->copy($public, $private, $files, $dryRun, $prefix);
    }

    /**
     * @param  array<int, string>  $files
     */
    private function copy(Filesystem $public, Filesystem $private, array $files, bool $dryRun, string $prefix): int
    {
        $copied = 0;
        $already = 0;
        $failed = 0;

        foreach ($files as $path) {
            if ($private->exists($path) && $this->sameContent($public, $private, $path)) {
                $already++;

                continue;
            }

            if ($dryRun) {
                $this->line('would_copy '.$path);
                $copied++;

                continue;
            }

            if ($this->copyOne($public, $private, $path)) {
                $copied++;
            } else {
                $this->error('copy_failed '.$path);
                $failed++;
            }
        }

        $this->info($prefix.'scanned='.count($files));
        $this->info($prefix.($dryRun ? 'would_copy=' : 'copied=').$copied);
        $this->info($prefix.'already_private='.$already);
        $this->info($prefix.'failed='.$failed);

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Writes to a temporary name, checks the hash, then renames, so a stopped run
     * never leaves a half-written file at the path MediaController serves.
     */
    private function copyOne(Filesystem $public, Filesystem $private, string $path): bool
    {
        $temp = $path.self::TEMP_SUFFIX;
        $stream = $public->readStream($path);
        if (! is_resource($stream)) {
            return false;
        }

        try {
            $written = $private->put($temp, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (! $written || $this->hash($public, $path) !== $this->hash($private, $temp)) {
            $private->delete($temp);

            return false;
        }

        $private->delete($path);

        return $private->move($temp, $path);
    }

    /**
     * @param  array<int, string>  $files
     */
    private function deletePublic(Filesystem $public, Filesystem $private, array $files, bool $dryRun, string $prefix): int
    {
        $deleted = 0;
        $kept = 0;

        foreach ($files as $path) {
            if (! $private->exists($path) || ! $this->sameContent($public, $private, $path)) {
                $this->warn('kept_not_copied '.$path);
                $kept++;

                continue;
            }

            if ($dryRun) {
                $this->line('would_delete '.$path);
            } else {
                $public->delete($path);
            }
            $deleted++;
        }

        if (! $dryRun) {
            foreach (PrivateMedia::MIGRATED_DIRECTORIES as $directory) {
                if ($public->allFiles($directory) === []) {
                    $public->deleteDirectory($directory);
                }
            }
        }

        $this->info($prefix.'scanned='.count($files));
        $this->info($prefix.($dryRun ? 'would_delete=' : 'deleted=').$deleted);
        $this->info($prefix.'kept_not_copied='.$kept);

        if ($kept > 0) {
            $this->warn('Some public files have no verified private copy. Run the copy step (without --delete-public), then run this again.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function sameContent(Filesystem $public, Filesystem $private, string $path): bool
    {
        $source = $this->hash($public, $path);

        return $source !== null && $source === $this->hash($private, $path);
    }

    private function hash(Filesystem $disk, string $path): ?string
    {
        $stream = $disk->readStream($path);
        if (! is_resource($stream)) {
            return null;
        }

        try {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);

            return hash_final($context);
        } finally {
            fclose($stream);
        }
    }
}
