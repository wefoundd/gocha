<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A menu or price-list photo or PDF the owner gave for AI extraction (3-05).
 * The file is on the private disk; payloads never carry a URL or the path.
 */
class BusinessDraftUpload extends Model
{
    public const FOLDER = 'business-drafts';

    protected $fillable = [
        'business_listing_id',
        'uploaded_by_user_id',
        'path',
        'mime',
        'bytes',
        'pages',
    ];

    protected $casts = [
        'bytes' => 'integer',
        'pages' => 'integer',
    ];

    public static function isUploadPath(string $path): bool
    {
        return str_starts_with($path, self::FOLDER.'/') && ! str_contains($path, '..');
    }

    /**
     * @return array<string, mixed>
     */
    public function toOwnerPayload(): array
    {
        return [
            'id' => $this->id,
            'businessId' => $this->business_listing_id,
            'kind' => $this->mime === 'application/pdf' ? 'pdf' : 'image',
            'mime' => $this->mime,
            'bytes' => $this->bytes,
            'pages' => $this->pages,
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
