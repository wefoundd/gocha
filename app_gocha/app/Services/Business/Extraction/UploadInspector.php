<?php

namespace App\Services\Business\Extraction;

use finfo;

/**
 * Checks an owner upload by its bytes, never its name or the client's
 * Content-Type (3-05): a JPEG, PNG or WebP photo, or a PDF. The magic bytes
 * and libmagic must agree. Photos are decoded far enough to read their size
 * (pixel cap); PDFs must not be encrypted and their pages are counted.
 */
final class UploadInspector
{
    public const MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    /** Decompressed bytes looked at per object stream, and in all. */
    private const OBJSTM_MAX_BYTES = 4 * 1024 * 1024;

    private const OBJSTM_TOTAL_BYTES = 16 * 1024 * 1024;

    private const OBJSTM_MAX_STREAMS = 200;

    /**
     * @return array{mime: string, extension: string, pages: int}
     *
     * @throws InvalidUploadException
     */
    public function inspect(string $bytes, int $maxPdfPages, int $maxPixels): array
    {
        $magic = $this->magicType($bytes);
        $sniffed = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if ($magic === null || $sniffed !== $magic) {
            throw new InvalidUploadException(InvalidUploadException::UNSUPPORTED_TYPE);
        }

        if ($magic === 'application/pdf') {
            if (preg_match('~/Encrypt\b~', $bytes) === 1) {
                throw new InvalidUploadException(InvalidUploadException::ENCRYPTED);
            }
            $pages = $this->countPdfPages($bytes);
            if ($pages < 1) {
                throw new InvalidUploadException(InvalidUploadException::UNREADABLE);
            }
            if ($pages > $maxPdfPages) {
                throw new InvalidUploadException(InvalidUploadException::TOO_MANY_PAGES);
            }

            return ['mime' => $magic, 'extension' => 'pdf', 'pages' => $pages];
        }

        $size = @getimagesizefromstring($bytes);
        if (! is_array($size) || ($size['mime'] ?? null) !== $magic || $size[0] < 32 || $size[1] < 32) {
            throw new InvalidUploadException(InvalidUploadException::UNREADABLE);
        }
        if ($size[0] * $size[1] > $maxPixels) {
            throw new InvalidUploadException(InvalidUploadException::IMAGE_TOO_LARGE);
        }

        return ['mime' => $magic, 'extension' => self::MIME_EXTENSIONS[$magic], 'pages' => 1];
    }

    private function magicType(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'image/png',
            strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            str_starts_with($bytes, '%PDF-') => 'application/pdf',
            default => null,
        };
    }

    /**
     * Page objects (`/Type /Page`) in the file and inside compressed object
     * streams (PDF 1.5+). When none are found, the largest `/Count` of a
     * `/Type /Pages` node. 0 when neither can be read. Incremental updates
     * can repeat a page object, so the count errs on the high side, which
     * only makes the page limit stricter.
     */
    public function countPdfPages(string $bytes): int
    {
        $texts = [$bytes];
        $total = 0;
        $streams = 0;
        if (preg_match_all('~/Type\s*/ObjStm\b~', $bytes, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as [, $offset]) {
                if (++$streams > self::OBJSTM_MAX_STREAMS || $total >= self::OBJSTM_TOTAL_BYTES) {
                    break;
                }
                $start = strpos($bytes, 'stream', $offset);
                $end = $start === false ? false : strpos($bytes, 'endstream', $start);
                if ($start === false || $end === false) {
                    continue;
                }
                $start += 6;
                $start += substr($bytes, $start, 2) === "\r\n" ? 2 : (in_array(substr($bytes, $start, 1), ["\n", "\r"], true) ? 1 : 0);
                $decoded = @zlib_decode(substr($bytes, $start, $end - $start), self::OBJSTM_MAX_BYTES);
                if (is_string($decoded)) {
                    $total += strlen($decoded);
                    $texts[] = $decoded;
                }
            }
        }

        $pages = 0;
        $count = 0;
        foreach ($texts as $text) {
            $pages += preg_match_all('~/Type\s*/Page(?![A-Za-z])~', $text);
            if (preg_match_all('~<<(?:(?!>>).){0,1000}?/Type\s*/Pages\b(?:(?!>>).){0,1000}?>>~s', $text, $nodes) > 0) {
                foreach ($nodes[0] as $node) {
                    if (preg_match('~/Count\s+(\d{1,6})\b~', $node, $c) === 1) {
                        $count = max($count, (int) $c[1]);
                    }
                }
            }
        }

        return $pages > 0 ? $pages : $count;
    }
}
