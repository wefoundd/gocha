<?php

namespace App\Services\Business;

use App\Exceptions\BusinessPhotoException;
use GdImage;

/**
 * Turns untrusted image bytes (an owner upload or a website download) into a
 * clean JPEG for the public disk (3-07):
 *
 *  - the type is decided from the bytes (JPEG, PNG, WebP or GIF), never from a
 *    file name or a Content-Type header; anything else is refused;
 *  - the pixel count is checked from the header BEFORE decoding, so a small
 *    file that claims to be 50,000 x 50,000 pixels is refused without being
 *    expanded in memory;
 *  - the JPEG EXIF orientation is applied, then the image is re-encoded with
 *    GD, which writes no metadata: EXIF, GPS, XMP, ICC and comments are all gone;
 *  - the longest side is capped, transparency is flattened onto white.
 *
 * Also used for AI draft menu photos (3-05) before they are stored and sent
 * to OpenAI, with that feature's limits.
 */
class BusinessPhotoProcessor
{
    public const UNSUPPORTED = 'unsupported_image';

    public const TOO_LARGE = 'image_too_large';

    public const TOO_SMALL = 'image_too_small';

    private const ALLOWED_TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF];

    /**
     * $limits replace config('gocha.business_photos') keys (3-05 menu uploads use their own).
     *
     * @param  array{max_pixels?: int, max_edge?: int, min_edge?: int, jpeg_quality?: int}  $limits
     * @return array{contents: string, width: int, height: int}
     *
     * @throws BusinessPhotoException with code unsupported_image, image_too_large or image_too_small
     */
    public function process(string $bytes, array $limits = []): array
    {
        $config = array_merge((array) config('gocha.business_photos'), $limits);
        $maxPixels = (int) $config['max_pixels'];
        $maxEdge = max(64, (int) $config['max_edge']);
        $minEdge = max(1, (int) $config['min_edge']);

        $info = $bytes === '' ? false : @getimagesizefromstring($bytes);
        if ($info === false || ! in_array($info[2] ?? null, self::ALLOWED_TYPES, true)) {
            throw $this->refuse(self::UNSUPPORTED);
        }
        [$width, $height, $type] = $info;
        if ($width < 1 || $height < 1) {
            throw $this->refuse(self::UNSUPPORTED);
        }
        if ($width * $height > $maxPixels) {
            throw $this->refuse(self::TOO_LARGE);
        }
        if (min($width, $height) < $minEdge) {
            throw $this->refuse(self::TOO_SMALL);
        }

        $this->ensureMemoryFor($width, $height);

        $source = @imagecreatefromstring($bytes);
        if (! $source instanceof GdImage) {
            throw $this->refuse(self::UNSUPPORTED);
        }

        try {
            if ($type === IMAGETYPE_JPEG) {
                $source = $this->applyOrientation($source, self::exifOrientation($bytes));
            }

            $srcWidth = imagesx($source);
            $srcHeight = imagesy($source);
            $scale = min(1.0, $maxEdge / max($srcWidth, $srcHeight));
            $outWidth = max(1, (int) round($srcWidth * $scale));
            $outHeight = max(1, (int) round($srcHeight * $scale));

            // A fresh truecolor canvas: nothing of the source file but its pixels.
            $canvas = imagecreatetruecolor($outWidth, $outHeight);
            imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
            imagealphablending($canvas, true);
            imagecopyresampled($canvas, $source, 0, 0, 0, 0, $outWidth, $outHeight, $srcWidth, $srcHeight);
            imageinterlace($canvas, true);

            ob_start();
            $ok = imagejpeg($canvas, null, max(40, min(95, (int) $config['jpeg_quality'])));
            $contents = (string) ob_get_clean();
            imagedestroy($canvas);

            if (! $ok || $contents === '') {
                throw $this->refuse(self::UNSUPPORTED);
            }

            return ['contents' => $contents, 'width' => $outWidth, 'height' => $outHeight];
        } finally {
            imagedestroy($source);
        }
    }

    /**
     * The EXIF Orientation (1..8) of a JPEG, 1 when absent or unreadable.
     * Our own small reader: the exif extension is not on every server.
     */
    public static function exifOrientation(string $jpeg): int
    {
        $length = strlen($jpeg);
        if ($length < 4 || substr($jpeg, 0, 2) !== "\xFF\xD8") {
            return 1;
        }

        $offset = 2;
        while ($offset + 4 <= $length) {
            if ($jpeg[$offset] !== "\xFF") {
                return 1;
            }
            $marker = ord($jpeg[$offset + 1]);
            if ($marker === 0xD9 || $marker === 0xDA) {
                return 1;   // end of image or start of scan: no EXIF before the pixels
            }
            $segment = unpack('n', substr($jpeg, $offset + 2, 2))[1];
            if ($segment < 2 || $offset + 2 + $segment > $length) {
                return 1;
            }
            if ($marker === 0xE1 && substr($jpeg, $offset + 4, 6) === "Exif\0\0") {
                return self::orientationFromTiff(substr($jpeg, $offset + 10, $segment - 8));
            }
            $offset += 2 + $segment;
        }

        return 1;
    }

    private static function orientationFromTiff(string $tiff): int
    {
        if (strlen($tiff) < 8) {
            return 1;
        }
        $order = substr($tiff, 0, 2);
        if ($order !== 'II' && $order !== 'MM') {
            return 1;
        }
        $short = $order === 'II' ? 'v' : 'n';
        $long = $order === 'II' ? 'V' : 'N';

        $ifd = unpack($long, substr($tiff, 4, 4))[1];
        if ($ifd + 2 > strlen($tiff)) {
            return 1;
        }
        $count = unpack($short, substr($tiff, $ifd, 2))[1];
        for ($i = 0; $i < min($count, 200); $i++) {
            $entry = $ifd + 2 + $i * 12;
            if ($entry + 12 > strlen($tiff)) {
                return 1;
            }
            if (unpack($short, substr($tiff, $entry, 2))[1] === 0x0112) {
                $value = unpack($short, substr($tiff, $entry + 8, 2))[1];

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    private function applyOrientation(GdImage $image, int $orientation): GdImage
    {
        $rotate = match ($orientation) {
            3, 4 => 180,
            5, 6 => 270,   // imagerotate turns counter-clockwise: 270 = 90 clockwise
            7, 8 => 90,
            default => 0,
        };
        if ($rotate !== 0) {
            $rotated = imagerotate($image, $rotate, 0);
            if ($rotated instanceof GdImage) {
                imagedestroy($image);
                $image = $rotated;
            }
        }
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        return $image;
    }

    /**
     * GD holds about 5 bytes per pixel while decoding and scaling. Raise the
     * memory limit for this request when it is lower than that (the pixel
     * cap keeps the number bounded).
     */
    private function ensureMemoryFor(int $width, int $height): void
    {
        $needed = $width * $height * 5 + 64 * 1024 * 1024;
        $current = self::bytes((string) ini_get('memory_limit'));
        if ($current !== -1 && $current < $needed) {
            @ini_set('memory_limit', (string) $needed);
        }
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $unit = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private function refuse(string $code): BusinessPhotoException
    {
        $message = match ($code) {
            self::TOO_LARGE => 'That image is too large.',
            self::TOO_SMALL => 'That image is too small. Use a photo at least '.(int) config('gocha.business_photos.min_edge').' pixels on each side.',
            default => 'Use a JPEG, PNG, WebP or GIF photo.',
        };

        return new BusinessPhotoException(strtoupper($code), $message, 422, ['reason' => $code]);
    }
}
