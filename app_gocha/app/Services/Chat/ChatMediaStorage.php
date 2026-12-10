<?php

namespace App\Services\Chat;

use App\Services\Media\PrivateMedia;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * The one place that knows where chat media (images, voice notes, files and
 * group-post offer images) is kept and how its URL is built. Since 1A-16 it is
 * on the private disk and every URL is a short-lived signed URL.
 */
class ChatMediaStorage
{
    public const DIRECTORY = 'conversation-media';

    public const POSTS_DIRECTORY = 'conversation-posts';

    public function __construct(private readonly PrivateMedia $media) {}

    public function diskName(): string
    {
        return $this->media->diskName();
    }

    public function disk(): Filesystem
    {
        return $this->media->disk();
    }

    /** The folder holding everything one user has sent; removed when the account is deleted. */
    public function directoryFor(int $userId): string
    {
        return self::DIRECTORY.'/'.$userId;
    }

    public function postsDirectoryFor(int $userId): string
    {
        return self::POSTS_DIRECTORY.'/'.$userId;
    }

    /** Stores an upload under a random name, keeping the extension the framework detects. */
    public function storeUpload(UploadedFile $file, int $userId): string
    {
        return (string) $file->store($this->directoryFor($userId), $this->diskName());
    }

    /** Stores a group-post offer image. */
    public function storeOfferImage(UploadedFile $file, int $userId): string
    {
        return (string) $file->store($this->postsDirectoryFor($userId), $this->diskName());
    }

    /**
     * Stores a local file under a random name with an extension chosen by the
     * server, so the file is never served as a type the client picked.
     */
    public function storeLocalFile(string $localPath, int $userId, string $extension): string
    {
        $path = $this->directoryFor($userId).'/'.Str::random(40).'.'.$extension;
        $stream = fopen($localPath, 'rb');
        try {
            $this->disk()->put($path, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $path;
    }

    /**
     * A signed URL for the file. Pass a download name to serve it as an
     * attachment (documents); images and voice notes play inline.
     */
    public function url(?string $path, ?string $downloadName = null): ?string
    {
        return $this->media->chatUrl($path, $downloadName);
    }

    /** Everything one user sent, on the private disk and any copy left on the old public disk. */
    public function deleteUserMedia(int $userId): void
    {
        $this->media->deleteDirectory($this->directoryFor($userId));
        $this->media->deleteDirectory($this->postsDirectoryFor($userId));
    }
}
