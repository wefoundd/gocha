<?php

namespace App\Services\Chat;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The one place that knows where chat media (images, voice notes, files) is
 * kept and how its URL is built. Plan task 1A-16 moves chat media to a private
 * disk: change the disk and url() here and every message type follows.
 */
class ChatMediaStorage
{
    public const DIRECTORY = 'conversation-media';

    public function diskName(): string
    {
        return (string) config('gocha.chat_media.disk', 'public');
    }

    public function disk(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    /** The folder holding everything one user has sent; removed when the account is deleted. */
    public function directoryFor(int $userId): string
    {
        return self::DIRECTORY.'/'.$userId;
    }

    /** Stores an upload under a random name, keeping the extension the framework detects. */
    public function storeUpload(UploadedFile $file, int $userId): string
    {
        return (string) $file->store($this->directoryFor($userId), $this->diskName());
    }

    /**
     * Stores a local file under a random name with an extension chosen by the
     * server, so the web server never serves it as a type the client picked.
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

    public function url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        return $this->disk()->url($path);
    }
}
