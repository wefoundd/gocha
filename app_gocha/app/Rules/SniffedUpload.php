<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * Checks an upload's first bytes against a short allow-list of file
 * signatures. The client's name and MIME type are not looked at.
 *
 * Laravel's `image` rule also accepts SVG, which is a document that can carry
 * script. A file stored as uploaded on app.gocha.ai and opened directly would
 * run that script on the app's origin, so every upload path uses
 * {@see self::image()} instead: `mimes` (finfo, which also picks the stored
 * extension) plus this signature check. SVG, HTML and XML have no raster
 * signature and are refused whatever they are called.
 */
class SniffedUpload implements ValidationRule
{
    /** Extensions a raster photo may be stored as without re-encoding. */
    public const PHOTO = ['jpg', 'jpeg', 'png', 'webp'];

    /** Photo kinds plus GIF, for the paths that accepted GIF before. */
    public const PHOTO_OR_GIF = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /** Extension => content family it must really be. */
    private const FAMILIES = [
        'jpg' => 'jpeg',
        'jpeg' => 'jpeg',
        'png' => 'png',
        'gif' => 'gif',
        'webp' => 'webp',
        'heic' => 'heic',
        'heif' => 'heic',
        'pdf' => 'pdf',
    ];

    /** ISO-BMFF brands of HEIC/HEIF still images. */
    private const HEIC_BRANDS = ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'mif1', 'msf1'];

    /**
     * @param  list<string>  $extensions
     */
    public function __construct(private readonly array $extensions) {}

    /**
     * Rules for an image that is stored as uploaded (not re-encoded).
     *
     * @param  list<string>  $extensions
     * @return list<mixed>
     */
    public static function image(int $maxKb, array $extensions = self::PHOTO_OR_GIF, string $presence = 'required'): array
    {
        return [
            $presence,
            'file',
            'mimes:'.implode(',', $extensions),
            new self($extensions),
            'max:'.$maxKb,
        ];
    }

    /** The content family named by the bytes, or null when it is not one we accept. */
    public static function family(string $head): ?string
    {
        if (strlen($head) < 12) {
            return null;
        }
        if (substr($head, 4, 4) === 'ftyp') {
            return in_array(strtolower(rtrim(substr($head, 8, 4))), self::HEIC_BRANDS, true) ? 'heic' : null;
        }

        return match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => 'jpeg',
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => 'png',
            str_starts_with($head, 'GIF87a'), str_starts_with($head, 'GIF89a') => 'gif',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'webp',
            str_starts_with($head, '%PDF-') => 'pdf',
            default => null,
        };
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $family = null;
        if ($value instanceof UploadedFile && $value->isValid()) {
            $path = $value->getRealPath();
            $head = $path !== false && $path !== '' ? @file_get_contents($path, false, null, 0, 32) : false;
            $family = is_string($head) ? self::family($head) : null;
        }

        $allowed = array_values(array_unique(array_filter(array_map(
            fn (string $extension) => self::FAMILIES[strtolower($extension)] ?? null,
            $this->extensions,
        ))));

        if ($family === null || ! in_array($family, $allowed, true)) {
            $fail('The :attribute must be a '.implode(', ', array_map('strtoupper', $allowed)).' file.');
        }
    }
}
