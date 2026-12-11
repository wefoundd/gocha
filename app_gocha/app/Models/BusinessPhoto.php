<?php

namespace App\Models;

use App\Support\BusinessPhotoStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use LogicException;

/**
 * One photo of a business listing (3-07, docs/design/business-photos.md).
 * The file is a JPEG re-encoded by the server (no EXIF, no GPS) on the public
 * disk. `source_url` is the website image the owner picked: untrusted text.
 */
class BusinessPhoto extends Model
{
    public const SOURCE_UPLOAD = 'upload';

    public const SOURCE_WEBSITE = 'website';

    protected $fillable = [
        'business_listing_id',
        'status',
        'reason',
        'source',
        'source_url',
        'path',
        'width',
        'height',
        'bytes',
        'is_cover',
        'sort_order',
        'rights_confirmed_by_user_id',
        'rights_confirmed_at',
        'rights_statement',
    ];

    protected $casts = [
        'width' => 'integer',
        'height' => 'integer',
        'bytes' => 'integer',
        'is_cover' => 'boolean',
        'sort_order' => 'integer',
        'rights_confirmed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Second line behind BusinessPhotoService::assertRights: no photo row
        // ever exists without the owner's rights statement.
        static::creating(function (self $photo) {
            if ($photo->rights_confirmed_at === null || $photo->rights_confirmed_by_user_id === null
                || (string) $photo->rights_statement === '') {
                throw new LogicException('A business photo needs the rights statement.');
            }
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(BusinessListing::class, 'business_listing_id');
    }

    public function isReady(): bool
    {
        return $this->status === BusinessPhotoStatus::READY && $this->path !== null;
    }

    public function url(): ?string
    {
        return $this->isReady() ? Storage::disk('public')->url((string) $this->path) : null;
    }

    /**
     * What anyone sees on the public business page.
     *
     * @return array<string, mixed>
     */
    public function toPublicPayload(): array
    {
        return [
            'id' => $this->id,
            'url' => $this->url(),
            'width' => $this->width,
            'height' => $this->height,
            'isCover' => $this->is_cover,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toOwnerPayload(): array
    {
        return array_merge($this->toPublicPayload(), [
            'status' => $this->status,
            'reason' => $this->reason,
            'source' => $this->source,
            'sourceUrl' => $this->source_url,
            'sortOrder' => $this->sort_order,
            'rightsConfirmedAt' => $this->rights_confirmed_at?->toIso8601String(),
            'rightsConfirmedByUserId' => $this->rights_confirmed_by_user_id,
            'createdAt' => $this->created_at?->toIso8601String(),
        ]);
    }
}
