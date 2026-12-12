<?php

namespace App\Models;

use App\Support\BusinessListingStatus;
use App\Support\BusinessPhotoStatus;
use App\Support\VerificationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

class BusinessListing extends Model
{
    protected $fillable = [
        'owner_user_id',
        'submitted_by_user_id',
        'slug',
        'name',
        'category',
        'description',
        'address',
        'phone',
        'email',
        'opening_hours',
        'no_physical_address',
        'website',
        'cover_photo_path',
        'logo_photo_path',
        'google_business_url',
        'google_place_id',
        'status',
        'verification_status',
        'verified_at',
        'submitted_at',
        'reviewed_at',
        'reviewed_by_user_id',
        'rejection_reason',
        'chat_enabled',
    ];

    // suspended_at, suspended_by_user_id and suspension_reason are set only
    // by BusinessListingService::suspend / unsuspend (forceFill), never mass-assigned.

    protected $casts = [
        'no_physical_address' => 'boolean',
        'verified_at' => 'datetime',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'suspended_at' => 'datetime',
        'chat_enabled' => 'boolean',
        'opening_hours' => 'array',
        'assistant_enabled' => 'boolean',
    ];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    public function verificationSubmissions(): HasMany
    {
        return $this->hasMany(VerificationSubmission::class);
    }

    /** Gallery photos (3-07), every status. */
    public function photos(): HasMany
    {
        return $this->hasMany(BusinessPhoto::class);
    }

    /** The gallery photo the owner made the cover, if it is ready (3-07). Eager-load it for lists. */
    public function coverPhoto(): HasOne
    {
        return $this->hasOne(BusinessPhoto::class)
            ->where('is_cover', true)
            ->where('status', BusinessPhotoStatus::READY)
            ->whereNotNull('path');
    }

    /**
     * Ready gallery photos in the owner's order, for the public business page.
     *
     * @return list<array<string, mixed>>
     */
    public function publicPhotosPayload(): array
    {
        return $this->photos()
            ->where('status', BusinessPhotoStatus::READY)
            ->whereNotNull('path')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (BusinessPhoto $photo) => $photo->toPublicPayload())
            ->values()
            ->all();
    }

    public function isApproved(): bool
    {
        return $this->status === BusinessListingStatus::APPROVED;
    }

    public function isVerified(): bool
    {
        return $this->verification_status === VerificationStatus::VERIFIED;
    }

    public function chatUserId(): int
    {
        return $this->owner_user_id;
    }

    /**
     * A gallery photo marked as cover (3-07) wins over the older single cover
     * upload. Uploading a new single cover clears the gallery mark, so the
     * owner's latest choice is what shows.
     */
    public function coverPhotoUrl(): ?string
    {
        return $this->coverPhoto?->url() ?? $this->publicPhotoUrl($this->cover_photo_path);
    }

    public function logoPhotoUrl(): ?string
    {
        return $this->publicPhotoUrl($this->logo_photo_path);
    }

    private function publicPhotoUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return Storage::disk('public')->url($path);
    }

    public function toSummaryPayload(): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'category' => $this->category,
            'status' => $this->status,
            'verificationStatus' => $this->verification_status,
            'isVerified' => $this->isVerified(),
            'chatEnabled' => $this->chat_enabled,
            'chatUserId' => $this->chatUserId(),
            'coverPhotoUrl' => $this->coverPhotoUrl(),
            'logoPhotoUrl' => $this->logoPhotoUrl(),
        ];
    }

    public function toPublicPayload(): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'category' => $this->category,
            'description' => $this->description,
            'address' => $this->address,
            'noPhysicalAddress' => $this->no_physical_address,
            // 3-05: set by the owner (listing edit or an approved AI draft).
            'phone' => $this->phone,
            'email' => $this->email,
            'openingHours' => is_array($this->opening_hours) ? $this->opening_hours : [],
            'website' => $this->website,
            'coverPhotoUrl' => $this->coverPhotoUrl(),
            'logoPhotoUrl' => $this->logoPhotoUrl(),
            // Google reviews are no longer stored (Places policy). Shipped app
            // builds read googleReviews.length, so keep the keys, always empty.
            'googleReviews' => [],
            'googleReviewsSyncedAt' => null,
            'verificationStatus' => $this->verification_status,
            'isVerified' => $this->isVerified(),
            'chatEnabled' => $this->chat_enabled,
            'chatUserId' => $this->chatUserId(),
            'ownerUserId' => $this->owner_user_id,
        ];
    }

    public function toOwnerPayload(): array
    {
        return array_merge($this->toPublicPayload(), [
            'status' => $this->status,
            'googleBusinessUrl' => $this->google_business_url,
            'googlePlaceId' => $this->google_place_id,
            'submittedAt' => $this->submitted_at?->toIso8601String(),
            'reviewedAt' => $this->reviewed_at?->toIso8601String(),
            'rejectionReason' => $this->rejection_reason,
            // 3-17: why an admin suspended it (the owner sees it in My listings).
            'suspensionReason' => $this->status === BusinessListingStatus::SUSPENDED ? $this->suspension_reason : null,
            // 4-10: the owner's switch for the automated assistant (default off).
            'assistantEnabled' => (bool) $this->assistant_enabled,
        ]);
    }
}
