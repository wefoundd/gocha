<?php

namespace App\Services\Chat;

use Illuminate\Http\UploadedFile;

/**
 * Decides what an uploaded voice note or file really is from its first bytes.
 * The MIME type and extension the client sends are never trusted: the stored
 * extension and the MIME type in the payload both come from here.
 */
class ChatUploadInspector
{
    private const HEAD_BYTES = 4096;

    /** MPEG-4 brands that are still images, not audio or video. */
    private const IMAGE_BRANDS = ['heic', 'heix', 'hevc', 'hevx', 'mif1', 'msf1', 'avif', 'avis'];

    /**
     * File extension => [content family it must really be, MIME type we report].
     * Same kinds as the app's document picker. No HTML, SVG, scripts or executables.
     */
    private const FILE_TYPES = [
        'pdf' => ['pdf', 'application/pdf'],
        'doc' => ['ole', 'application/msword'],
        'xls' => ['ole', 'application/vnd.ms-excel'],
        'ppt' => ['ole', 'application/vnd.ms-powerpoint'],
        'docx' => ['zip', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xlsx' => ['zip', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'pptx' => ['zip', 'application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        'zip' => ['zip', 'application/zip'],
        'rar' => ['rar', 'application/vnd.rar'],
        'txt' => ['text', 'text/plain'],
        'jpg' => ['jpeg', 'image/jpeg'],
        'jpeg' => ['jpeg', 'image/jpeg'],
        'png' => ['png', 'image/png'],
        'gif' => ['gif', 'image/gif'],
        'webp' => ['webp', 'image/webp'],
        'mp4' => ['mp4', 'video/mp4'],
        'm4v' => ['mp4', 'video/mp4'],
        'mov' => ['mp4', 'video/quicktime'],
        'webm' => ['webm', 'video/webm'],
    ];

    /**
     * A voice note: AAC in MPEG-4 (phones, Safari), or Opus in WebM/Ogg (other browsers).
     *
     * @return array{extension: string, mimeType: string}|null null when it is not audio we accept
     */
    public function inspectVoice(UploadedFile $file): ?array
    {
        return match ($this->family($this->head($file))) {
            'mp4' => ['extension' => 'm4a', 'mimeType' => 'audio/mp4'],
            'webm' => ['extension' => 'webm', 'mimeType' => 'audio/webm'],
            'ogg' => ['extension' => 'ogg', 'mimeType' => 'audio/ogg'],
            default => null,
        };
    }

    /**
     * A document: the extension must be on the list and the content must match it.
     *
     * @return array{extension: string, mimeType: string}|null null when the type is not allowed or is spoofed
     */
    public function inspectFile(UploadedFile $file): ?array
    {
        $extension = strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));
        $expected = self::FILE_TYPES[$extension] ?? null;
        if ($expected === null) {
            return null;
        }

        $head = $this->head($file);
        $family = $expected[0] === 'text'
            ? ($this->looksLikeText($head) ? 'text' : null)
            : $this->family($head);
        if ($family !== $expected[0]) {
            return null;
        }

        return ['extension' => $extension === 'jpeg' ? 'jpg' : $extension, 'mimeType' => $expected[1]];
    }

    private function head(UploadedFile $file): string
    {
        $path = $file->getRealPath();
        if ($path === false || $path === '') {
            return '';
        }
        $bytes = @file_get_contents($path, false, null, 0, self::HEAD_BYTES);

        return $bytes === false ? '' : $bytes;
    }

    /** The content family named by the file's signature, or null when it is unknown. */
    private function family(string $head): ?string
    {
        if (strlen($head) < 12) {
            return null;
        }

        if (substr($head, 4, 4) === 'ftyp') {
            return in_array(strtolower(rtrim(substr($head, 8, 4))), self::IMAGE_BRANDS, true) ? null : 'mp4';
        }
        if (str_starts_with($head, "\x1A\x45\xDF\xA3")) {
            // EBML: WebM names its doctype in the header; plain Matroska is not accepted.
            return str_contains(substr($head, 0, 64), 'webm') ? 'webm' : null;
        }

        return match (true) {
            str_starts_with($head, 'OggS') => 'ogg',
            str_starts_with($head, '%PDF-') => 'pdf',
            str_starts_with($head, "PK\x03\x04"), str_starts_with($head, "PK\x05\x06") => 'zip',
            str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") => 'ole',
            str_starts_with($head, "Rar!\x1A\x07") => 'rar',
            str_starts_with($head, "\xFF\xD8\xFF") => 'jpeg',
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => 'png',
            str_starts_with($head, 'GIF87a'), str_starts_with($head, 'GIF89a') => 'gif',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'webp',
            default => null,
        };
    }

    /** Plain text has no NUL bytes and is not another known format given a .txt name. */
    private function looksLikeText(string $head): bool
    {
        return $head !== ''
            && ! str_contains($head, "\0")
            && $this->family(str_pad($head, 12)) === null;
    }
}
