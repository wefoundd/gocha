<?php

namespace App\Services\Media;

use App\Models\VerificationSubmission;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Files that only the people in a conversation (or an admin) may read: chat
 * media, group-post offer images and verification documents (plan task 1A-16).
 *
 * They live on the private disk, outside the web root, and are read only
 * through short-lived signed URLs handled by MediaController. Paths stored in
 * the database are relative and identical on both disks, so moving a file from
 * the old public disk to the private one needs no database change.
 *
 * Transition: files uploaded before 1A-16 sit on the public disk until the
 * operator runs `gocha:media-make-private`. Until that copy has run, reads fall
 * back to the public disk, so nothing breaks between deploy and migration.
 */
class PrivateMedia
{
    /** Top-level folders that hold private media. Nothing else is served by MediaController. */
    public const CHAT_PREFIXES = ['conversation-media/', 'conversation-posts/'];

    public const VERIFICATION_PREFIX = 'verification/';

    /** Every folder the migration command moves from the public disk. */
    public const MIGRATED_DIRECTORIES = ['conversation-media', 'conversation-posts', 'verification'];

    /** Server-chosen extensions => Content-Type. Anything else is served as a download. */
    private const CONTENT_TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'heic' => 'image/heic',
        'heif' => 'image/heif',
        'bmp' => 'image/bmp',
        'svg' => 'image/svg+xml',
        'm4a' => 'audio/mp4',
        'ogg' => 'audio/ogg',
        'webm' => 'video/webm',
        'mp4' => 'video/mp4',
        'm4v' => 'video/mp4',
        'mov' => 'video/quicktime',
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'xls' => 'application/vnd.ms-excel',
        'ppt' => 'application/vnd.ms-powerpoint',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'zip' => 'application/zip',
        'rar' => 'application/vnd.rar',
        'txt' => 'text/plain; charset=UTF-8',
    ];

    public function diskName(): string
    {
        return (string) config('gocha.private_media.disk', 'private');
    }

    public function disk(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    public function legacyDiskName(): string
    {
        return (string) config('gocha.private_media.legacy_disk', 'public');
    }

    /** The public disk the files used to be on. Read-only fallback during the transition. */
    public function legacyDisk(): Filesystem
    {
        return Storage::disk($this->legacyDiskName());
    }

    /** Removes files from the private disk and from the old public location. */
    public function delete(array $paths): void
    {
        $paths = array_values(array_filter($paths, fn ($path) => is_string($path) && $path !== ''));
        if ($paths === []) {
            return;
        }
        $this->disk()->delete($paths);
        $this->legacyDisk()->delete($paths);
    }

    public function deleteDirectory(string $directory): void
    {
        $this->disk()->deleteDirectory($directory);
        $this->legacyDisk()->deleteDirectory($directory);
    }

    /**
     * Signed URL for a chat file (a message's media or an offer image).
     *
     * @param  string|null  $downloadName  set to serve as an attachment with this file name
     */
    public function chatUrl(?string $path, ?string $downloadName = null): ?string
    {
        if ($path === null || $path === '' || ! self::isChatPath($path)) {
            return null;
        }

        $parameters = ['path' => $path];
        if ($downloadName !== null) {
            $parameters['dl'] = 1;
            $parameters['name'] = $downloadName;
        }

        return $this->sign('media.chat', $parameters);
    }

    /** Signed URL for a verification document. Only ever put in admin responses. */
    public function verificationUrl(VerificationSubmission $submission): ?string
    {
        if (! is_string($submission->document_path) || $submission->document_path === '') {
            return null;
        }

        return $this->sign('media.verification', ['verificationSubmission' => $submission->id]);
    }

    /**
     * The local file to stream: the private copy, or the public copy while the
     * migration has not copied it yet. Null when neither exists.
     */
    public function resolve(string $path): ?string
    {
        foreach ([$this->disk(), $this->legacyDisk()] as $disk) {
            if ($disk->exists($path)) {
                return $disk->path($path);
            }
        }

        return null;
    }

    public static function isChatPath(string $path): bool
    {
        if (! self::isSafePath($path)) {
            return false;
        }
        foreach (self::CHAT_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public static function isVerificationPath(string $path): bool
    {
        return self::isSafePath($path) && str_starts_with($path, self::VERIFICATION_PREFIX);
    }

    public static function contentType(string $path): string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return self::CONTENT_TYPES[$extension] ?? 'application/octet-stream';
    }

    /** Images (not SVG), audio and video may be shown in the page; everything else downloads. */
    public static function canBeInline(string $contentType): bool
    {
        if ($contentType === 'image/svg+xml') {
            return false;
        }

        return str_starts_with($contentType, 'image/')
            || str_starts_with($contentType, 'audio/')
            || str_starts_with($contentType, 'video/');
    }

    /**
     * When a URL signed now stops working. The expiry is rounded up to the next
     * bucket so a payload fetched twice within one bucket carries the same URL,
     * which keeps browser and image caches (keyed by URL) useful.
     */
    public function expiresAt(): Carbon
    {
        $ttl = max(1, (int) config('gocha.private_media.url_ttl_minutes', 360)) * 60;
        $bucket = max(1, (int) config('gocha.private_media.url_bucket_minutes', 60)) * 60;
        $expires = Carbon::now()->getTimestamp() + $ttl;

        return Carbon::createFromTimestamp((int) (ceil($expires / $bucket) * $bucket));
    }

    /**
     * The signature covers the path and query only, not the host, so a URL built
     * by a queue worker (APP_URL) and one built in a request validate the same way.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function sign(string $route, array $parameters): string
    {
        return URL::to(URL::temporarySignedRoute($route, $this->expiresAt(), $parameters, false));
    }

    private static function isSafePath(string $path): bool
    {
        return $path !== ''
            && ! str_contains($path, '..')
            && ! str_contains($path, '\\')
            && ! str_contains($path, "\0")
            && ! str_starts_with($path, '/');
    }
}
