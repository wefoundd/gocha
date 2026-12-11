<?php

namespace App\Services\Business\Extraction;

use RuntimeException;

/** An owner upload that is refused; the message is a reason code. */
class InvalidUploadException extends RuntimeException
{
    public const UNSUPPORTED_TYPE = 'unsupported_type';

    public const UNREADABLE = 'unreadable';

    public const ENCRYPTED = 'encrypted';

    public const TOO_MANY_PAGES = 'too_many_pages';

    public const IMAGE_TOO_LARGE = 'image_too_large';

    /** A PDF whose page count cannot be read with certainty (fail closed). */
    public const PDF_UNREADABLE = 'pdf_unreadable';

    public const PDF_TOO_LARGE = 'pdf_too_large';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }

    /** Words for the owner. */
    public function userMessage(): string
    {
        return match ($this->reason) {
            self::UNSUPPORTED_TYPE => 'Upload a photo (JPEG, PNG or WebP) or a PDF.',
            self::ENCRYPTED => 'This PDF is password protected. Upload one without a password.',
            self::TOO_MANY_PAGES => 'This PDF has too many pages. Upload at most '.(int) config('gocha.business_extraction.max_pdf_pages', 10).' pages.',
            self::IMAGE_TOO_LARGE => 'This photo is too large. Upload a smaller one.',
            self::PDF_UNREADABLE => 'This PDF could not be read safely. Save it again as a PDF, or upload photos of the pages.',
            self::PDF_TOO_LARGE => 'This PDF is too large. Upload one of at most '.(int) round((int) config('gocha.business_extraction.pdf_max_kb', 5120) / 1024).' MB.',
            default => 'This file could not be read. Try another photo or PDF.',
        };
    }
}
