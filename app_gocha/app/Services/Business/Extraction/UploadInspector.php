<?php

namespace App\Services\Business\Extraction;

use finfo;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Checks an owner upload by its bytes, never its name or the client's
 * Content-Type (3-05): a JPEG, PNG or WebP photo, or a PDF. The magic bytes
 * and libmagic must agree. Photos are decoded far enough to read their size
 * (pixel cap); PDFs must not be encrypted and their pages are counted.
 *
 * PDF bodies are untrusted and are never run through a regular expression:
 * every scan is strpos/strspn with fixed windows, so the time is linear in
 * the bytes, and the bytes looked at are capped. The page count fails
 * closed: when it cannot be read with certainty the file is refused
 * (`pdf_unreadable`). When `gocha.business_extraction.pdfinfo_path` names
 * poppler's `pdfinfo` or `qpdf`, that tool's count is used instead.
 */
final class UploadInspector
{
    public const MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    /** A PDF larger than this is not scanned at all. */
    public const MAX_SCAN_BYTES = 16 * 1024 * 1024;

    /** Decompressed bytes per object stream, and for all of them together. */
    public const OBJSTM_MAX_BYTES = 4 * 1024 * 1024;

    public const OBJSTM_TOTAL_BYTES = 16 * 1024 * 1024;

    /** More object streams than this, or more page tree nodes, and the file is refused. */
    public const OBJSTM_MAX_STREAMS = 200;

    public const MAX_PAGE_NODES = 1000;

    /** `/Type` entries in the whole file and its object streams; a 10-page menu has a few hundred. */
    public const MAX_TYPE_ENTRIES = 50_000;

    /**
     * `#` characters looked at in all. Random compressed bytes hold about
     * one in 256 (some 20,000 in a 5 MB file); a file built to hold millions
     * is refused instead of costing seconds.
     */
    public const MAX_ESCAPE_CHECKS = 64_000;

    /** Seconds the optional pdfinfo or qpdf run may take. */
    public const TOOL_TIMEOUT = 5;

    /** PDF white space and delimiters (ISO 32000-1, 7.2.2). */
    private const WS = "\x00\t\n\x0C\r ";

    private const DELIMS = "\x00\t\n\x0C\r ()<>[]{}/%";

    /** Dictionary windows: how far a page tree node's `<<` and `>>` may be from its `/Type`. */
    private const DICT_WINDOW = 4096;

    /** An escaped name longer than this cannot spell any of the names below. */
    private const MAX_ESCAPED_NAME = 64;

    /** Names that steer the page count; written with `#xx` escapes they make the file unreadable. */
    private const SENSITIVE_NAMES = ['Type', 'Page', 'Pages', 'Count', 'Kids', 'Parent', 'ObjStm', 'Filter', 'FlateDecode', 'DecodeParms', 'Length', 'Encrypt', 'Root', 'Catalog', 'XRef', 'Extends'];

    /**
     * @return array{mime: string, extension: string, pages: int}
     *
     * @throws InvalidUploadException
     */
    public function inspect(string $bytes, int $maxPdfPages, int $maxPixels, int $maxPdfBytes = self::MAX_SCAN_BYTES): array
    {
        $magic = $this->magicType($bytes);
        if ($magic === null) {
            throw new InvalidUploadException(InvalidUploadException::UNSUPPORTED_TYPE);
        }
        if ($magic === 'application/pdf' && strlen($bytes) > min($maxPdfBytes, self::MAX_SCAN_BYTES)) {
            throw new InvalidUploadException(InvalidUploadException::PDF_TOO_LARGE);
        }
        $sniffed = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if ($sniffed !== $magic) {
            throw new InvalidUploadException(InvalidUploadException::UNSUPPORTED_TYPE);
        }

        if ($magic === 'application/pdf') {
            if ($this->hasName($bytes, 'Encrypt')) {
                throw new InvalidUploadException(InvalidUploadException::ENCRYPTED);
            }
            $pages = $this->toolPath() !== null ? $this->countWithTool($bytes) : $this->countPdfPages($bytes);
            if ($pages < 1) {
                throw new InvalidUploadException(InvalidUploadException::PDF_UNREADABLE);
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
        if ($maxPixels < $size[0] * $size[1]) {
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

    // ------------------------------------------------------------ optional tool

    /** The configured pdfinfo or qpdf binary, when it can be run. */
    public function toolPath(): ?string
    {
        $path = config('gocha.business_extraction.pdfinfo_path');

        return is_string($path) && $path !== '' && is_file($path) && is_executable($path) ? $path : null;
    }

    /**
     * The page count from poppler's `pdfinfo` or from `qpdf --show-npages`,
     * run on a temporary copy with a timeout. Anything but a clean answer is
     * 0 (refused): the tool is authoritative when configured.
     */
    public function countWithTool(string $bytes): int
    {
        $tool = $this->toolPath();
        if ($tool === null) {
            return 0;
        }
        $file = tempnam(sys_get_temp_dir(), 'gocha-pdf-');
        if ($file === false) {
            return 0;
        }

        try {
            if (file_put_contents($file, $bytes) !== strlen($bytes)) {
                return 0;
            }
            $qpdf = str_contains(strtolower(basename($tool)), 'qpdf');
            $process = new Process($qpdf ? [$tool, '--show-npages', $file] : [$tool, $file], null, ['LC_ALL' => 'C']);
            $process->setTimeout(self::TOOL_TIMEOUT);
            $process->run();
            if (! $process->isSuccessful()) {
                return 0;
            }

            return $qpdf ? $this->qpdfPages($process->getOutput()) : $this->pdfinfoPages($process->getOutput());
        } catch (Throwable) {
            return 0;
        } finally {
            @unlink($file);
        }
    }

    /**
     * pdfinfo prints document metadata (the title, written by whoever made
     * the file) before `Pages:`. Exactly one line may start with `Pages:`,
     * and an encrypted file is refused.
     */
    private function pdfinfoPages(string $output): int
    {
        $pages = null;
        foreach (explode("\n", $output) as $line) {
            if (str_starts_with($line, 'Encrypted:') && str_starts_with(ltrim(substr($line, 10)), 'yes')) {
                return 0;
            }
            if (str_starts_with($line, 'Pages:')) {
                if ($pages !== null) {
                    return 0;
                }
                $pages = trim(substr($line, 6));
            }
        }

        return $pages !== null && $pages !== '' && strlen($pages) <= 7 && ctype_digit($pages) ? (int) $pages : 0;
    }

    private function qpdfPages(string $output): int
    {
        $pages = trim($output);

        return $pages !== '' && strlen($pages) <= 7 && ctype_digit($pages) ? (int) $pages : 0;
    }

    // ------------------------------------------------------------ byte scan

    /**
     * Pages of a PDF from its bytes, or 0 when they cannot be counted with
     * certainty. Linear time, no regular expressions, bytes capped.
     *
     * Counts `/Type /Page` objects in the file and inside FlateDecode object
     * streams (PDF 1.5+), and reads `/Count` from the page tree nodes
     * (`/Type /Pages`, the root having the largest). Both must agree.
     * Refused (0): a sensitive name written with `#` escapes, a `/Type`
     * whose value is not a plain name, an object stream with another filter,
     * decode parameters, a decode failure or more than the size caps, more
     * object streams, page tree nodes, `/Type` entries or `#` characters
     * than the caps, a page tree node without one plain `/Count`, or a
     * count that disagrees.
     */
    public function countPdfPages(string $bytes): int
    {
        if (strlen($bytes) > self::MAX_SCAN_BYTES) {
            return 0;
        }

        $state = ['pages' => 0, 'count' => null, 'nodes' => 0, 'streams' => [], 'decoded' => 0, 'streamEnd' => 0, 'types' => 0, 'escapes' => 0];
        if (! $this->scan($bytes, true, $state)) {
            return 0;
        }

        foreach ($state['streams'] as $data) {
            // zlib_decode's limit is approximate (it stops near it): checked again.
            $decoded = @zlib_decode($data, self::OBJSTM_MAX_BYTES);
            if (! is_string($decoded) || strlen($decoded) > self::OBJSTM_MAX_BYTES) {
                return 0;   // corrupt, or larger than the per-stream cap
            }
            $state['decoded'] += strlen($decoded);
            if ($state['decoded'] > self::OBJSTM_TOTAL_BYTES) {
                return 0;
            }
            if (! $this->scan($decoded, false, $state)) {
                return 0;
            }
        }

        $count = $state['count'];
        if ($count === null || $count < 1 || $state['pages'] !== $count) {
            return 0;
        }

        return $count;
    }

    /**
     * One pass over a text (the file, or one decoded object stream).
     *
     * @param  array{pages: int, count: int|null, nodes: int, streams: list<string>, decoded: int, streamEnd: int, types: int, escapes: int}  $state
     */
    private function scan(string $text, bool $topLevel, array &$state): bool
    {
        if ($this->hasEscapedSensitiveName($text, $state['escapes'])) {
            return false;
        }

        $length = strlen($text);
        $cursor = 0;
        while (($at = strpos($text, '/Type', $cursor)) !== false) {
            $cursor = $at + 5;
            if ($cursor < $length && strspn($text, self::DELIMS, $cursor, 1) === 0) {
                continue;   // a longer name such as /Type1
            }
            if (++$state['types'] > self::MAX_TYPE_ENTRIES) {
                return false;
            }
            $value = $cursor + strspn($text, self::WS, $cursor);
            if ($value >= $length || $text[$value] !== '/') {
                return false;   // a comment, a reference or anything but a plain name
            }
            $nameLength = strcspn($text, self::DELIMS, $value + 1, self::MAX_ESCAPED_NAME + 1);
            $name = substr($text, $value + 1, $nameLength);
            $cursor = $value + 1 + $nameLength;

            if ($name === 'Page') {
                $state['pages']++;
            } elseif ($name === 'Pages') {
                if (++$state['nodes'] > self::MAX_PAGE_NODES) {
                    return false;
                }
                $count = $this->nodeCount($text, $at);
                if ($count === null) {
                    return false;
                }
                $state['count'] = max($state['count'] ?? 0, $count);
            } elseif ($name === 'ObjStm') {
                // An object stream cannot hold another stream.
                if (! $topLevel || count($state['streams']) >= self::OBJSTM_MAX_STREAMS) {
                    return false;
                }
                // Streams do not overlap: a dictionary inside the previous
                // stream's data is refused, which also keeps every search
                // for `endstream` moving forward (linear time).
                if ($at < $state['streamEnd']) {
                    return false;
                }
                $data = $this->objectStreamData($text, $at, $state['streamEnd']);
                if ($data === false) {
                    return false;
                }
                if ($data !== null) {
                    // Compressed bytes are skipped; an unfiltered stream's
                    // objects are plain text and are scanned in place.
                    $state['streams'][] = $data;
                    $cursor = max($cursor, $state['streamEnd']);
                }
            }
        }

        return true;
    }

    /**
     * Whether a sensitive name is written with `#xx` escapes anywhere
     * (`/Ty#70e`, `/P#61ge`), or there are too many `#` to look at. Each
     * run of regular characters is looked at once, from its first `#`, so
     * the time is linear.
     */
    private function hasEscapedSensitiveName(string $text, int &$checks): bool
    {
        $cursor = 0;
        while (($hash = strpos($text, '#', $cursor)) !== false) {
            if (++$checks > self::MAX_ESCAPE_CHECKS) {
                return true;   // refused: too many to look at
            }
            $runEnd = $hash + strcspn($text, self::DELIMS, $hash);
            $from = max($cursor, $hash - self::MAX_ESCAPED_NAME);
            $before = substr($text, $from, $hash - $from);
            $regular = strcspn(strrev($before), self::DELIMS);
            if ($regular < strlen($before)) {
                $slash = $hash - $regular - 1;
                if ($text[$slash] === '/' && $runEnd - $slash - 1 <= self::MAX_ESCAPED_NAME
                    && in_array(self::decodeName(substr($text, $slash + 1, $runEnd - $slash - 1)), self::SENSITIVE_NAMES, true)) {
                    return true;
                }
            }
            $cursor = $runEnd;
        }

        return false;
    }

    private static function decodeName(string $name): string
    {
        $out = '';
        $length = strlen($name);
        for ($i = 0; $i < $length; $i++) {
            if ($name[$i] === '#' && $i + 2 < $length && ctype_xdigit(substr($name, $i + 1, 2))) {
                $out .= chr((int) hexdec(substr($name, $i + 1, 2)));
                $i += 2;
            } else {
                $out .= $name[$i];
            }
        }

        return $out;
    }

    /** Whether the text holds the name `/$name` as a whole token. */
    private function hasName(string $text, string $name): bool
    {
        $token = '/'.$name;
        $cursor = 0;
        while (($at = strpos($text, $token, $cursor)) !== false) {
            $cursor = $at + strlen($token);
            if ($cursor >= strlen($text) || strspn($text, self::DELIMS, $cursor, 1) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The dictionary around the `/Type` at $at: the nearest `<<` before it
     * (with no `>>` in between) and its matching `>>`, both within a fixed
     * window. Returns [start of `<<`, end after `>>`] or null.
     *
     * @return array{0: int, 1: int}|null
     */
    private function enclosingDictionary(string $text, int $at): ?array
    {
        $from = max(0, $at - self::DICT_WINDOW);
        $before = substr($text, $from, $at - $from);
        $open = strrpos($before, '<<');
        if ($open === false || str_contains(substr($before, $open + 2), '>>')) {
            return null;
        }
        $start = $from + $open;

        // Inside a fixed window only, so a missing `>>` costs no more than the window.
        $window = substr($text, $start, 2 * self::DICT_WINDOW);
        $depth = 0;
        $i = 0;
        $nextOpen = strpos($window, '<<');
        while (true) {
            $nextClose = strpos($window, '>>', $i);
            if ($nextClose === false) {
                return null;
            }
            if ($nextOpen !== false && $nextOpen < $i) {
                $nextOpen = strpos($window, '<<', $i);
            }
            if ($nextOpen !== false && $nextOpen < $nextClose) {
                $depth++;
                $i = $nextOpen + 2;

                continue;
            }
            $depth--;
            $i = $nextClose + 2;
            if ($depth === 0) {
                return [$start, $start + $i];
            }
        }
    }

    /**
     * The direct integer value of the one `/$key` in text[$start..$end), or
     * null when it is missing, repeated, a reference or not an integer.
     */
    private function directInteger(string $text, int $start, int $end, string $key): ?int
    {
        $dict = substr($text, $start, $end - $start);
        $token = '/'.$key;
        $found = null;
        $cursor = 0;
        while (($at = strpos($dict, $token, $cursor)) !== false) {
            $cursor = $at + strlen($token);
            if ($cursor < strlen($dict) && strspn($dict, self::DELIMS, $cursor, 1) === 0) {
                continue;
            }
            if ($found !== null) {
                return null;
            }
            $digits = $cursor + strspn($dict, self::WS, $cursor);
            $digitCount = strspn($dict, '0123456789', $digits, 9);
            if ($digitCount === 0 || $digitCount > 8) {
                return null;
            }
            $after = $digits + $digitCount;
            $next = $after + strspn($dict, self::WS, $after);
            // `/Count 3 0 R` is a reference: refused.
            if ($next >= strlen($dict) || ! in_array($dict[$next], ['/', '>'], true)) {
                return null;
            }
            $found = (int) substr($dict, $digits, $digitCount);
        }

        return $found;
    }

    private function nodeCount(string $text, int $typeAt): ?int
    {
        $dict = $this->enclosingDictionary($text, $typeAt);

        return $dict === null ? null : $this->directInteger($text, $dict[0], $dict[1], 'Count');
    }

    /**
     * The raw data of the object stream whose dictionary holds the `/Type`
     * at $at: a string to inflate (FlateDecode), null when it has no filter
     * (its objects are plain text in the file and were scanned already), or
     * false when it cannot be read with certainty.
     */
    private function objectStreamData(string $text, int $at, int &$streamEnd): string|false|null
    {
        $dict = $this->enclosingDictionary($text, $at);
        if ($dict === null) {
            return false;
        }
        [$start, $end] = $dict;
        $body = substr($text, $start + 2, $end - $start - 4);
        if ($this->hasName($body, 'DecodeParms') || $this->hasName($body, 'DP')) {
            return false;   // predictors would hide the objects from the scan
        }

        $flate = false;
        if ($this->hasName($body, 'Filter')) {
            $filter = $this->filterValue($body);
            if ($filter !== 'FlateDecode') {
                return false;
            }
            $flate = true;
        }

        // `stream` follows the dictionary, then CRLF or LF.
        $keyword = $end + strspn($text, self::WS, $end);
        if (substr($text, $keyword, 6) !== 'stream') {
            return false;
        }
        $dataStart = $keyword + 6;
        if (substr($text, $dataStart, 2) === "\r\n") {
            $dataStart += 2;
        } elseif (($text[$dataStart] ?? '') === "\n") {
            $dataStart += 1;
        } else {
            return false;
        }
        $length = $this->directInteger($text, $start, $end, 'Length');
        if ($length !== null && $dataStart + $length <= strlen($text)) {
            $dataEnd = $dataStart + $length;
        } else {
            $dataEnd = strpos($text, 'endstream', $dataStart);
            if ($dataEnd === false) {
                return false;
            }
        }
        $streamEnd = $dataEnd;

        return $flate ? substr($text, $dataStart, $dataEnd - $dataStart) : null;
    }

    /**
     * The single filter of a dictionary body: `/Filter /X` or `/Filter [/X]`.
     * Null for a chain, a reference, or more than one `/Filter`.
     */
    private function filterValue(string $body): ?string
    {
        $at = strpos($body, '/Filter');
        if ($at === false || strpos($body, '/Filter', $at + 7) !== false) {
            return null;
        }
        $i = $at + 7;
        $i += strspn($body, self::WS, $i);
        $bracket = ($body[$i] ?? '') === '[';
        if ($bracket) {
            $i++;
            $i += strspn($body, self::WS, $i);
        }
        if (($body[$i] ?? '') !== '/') {
            return null;
        }
        $nameLength = strcspn($body, self::DELIMS, $i + 1, self::MAX_ESCAPED_NAME + 1);
        $name = substr($body, $i + 1, $nameLength);
        $i += 1 + $nameLength;
        if ($bracket) {
            $i += strspn($body, self::WS, $i);
            if (($body[$i] ?? '') !== ']') {
                return null;
            }
        }

        return $name;
    }
}
