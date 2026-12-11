<?php

namespace App\Services\Business;

use App\Models\BusinessListing;
use App\Models\Conversation;
use App\Models\User;
use App\Models\VerificationSubmission;
use App\Services\Business\Extraction\BusinessDraftService;
use App\Services\Commerce\CommerceService;
use App\Services\Media\PrivateMedia;
use App\Support\BusinessListingStatus;
use App\Support\OpeningHours;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BusinessListingService
{
    public const SUSPENDED_MESSAGE = 'Gocha suspended this listing. Contact support.';

    public function create(User $user, array $data, bool $submit = true): BusinessListing
    {
        $slug = $this->uniqueSlug($data['name']);

        $listing = BusinessListing::query()->create([
            'owner_user_id' => $user->id,
            'submitted_by_user_id' => $user->id,
            'slug' => $slug,
            'name' => $data['name'],
            'category' => $data['category'] ?? null,
            'description' => $data['description'] ?? null,
            'address' => ($data['no_physical_address'] ?? false) ? null : ($data['address'] ?? null),
            'no_physical_address' => (bool) ($data['no_physical_address'] ?? false),
            'website' => $data['website'] ?? null,
            'google_business_url' => $data['google_business_url'] ?? null,
            'google_place_id' => $data['google_place_id'] ?? null,
            'status' => $submit ? BusinessListingStatus::PENDING_REVIEW : BusinessListingStatus::DRAFT,
            'submitted_at' => $submit ? now() : null,
            'chat_enabled' => true,
        ]);

        return $listing->fresh();
    }

    public function update(BusinessListing $listing, array $data): BusinessListing
    {
        // Status checks and the write on the locked row (3-17: a suspension
        // made meanwhile is seen, never edited around).
        return DB::transaction(fn () => $this->updateLocked($this->lockedRow($listing), $data));
    }

    private function updateLocked(BusinessListing $listing, array $data): BusinessListing
    {
        if ($listing->status === BusinessListingStatus::SUSPENDED) {
            throw ValidationException::withMessages([
                'listing' => [self::SUSPENDED_MESSAGE],
            ]);
        }

        if (! $this->canEdit($listing)) {
            throw ValidationException::withMessages([
                'listing' => ['This listing cannot be edited while it is under review.'],
            ]);
        }

        $listing->forceFill([
            'name' => $data['name'] ?? $listing->name,
            'category' => $data['category'] ?? $listing->category,
            'description' => $data['description'] ?? $listing->description,
            'no_physical_address' => (bool) ($data['no_physical_address'] ?? $listing->no_physical_address),
            'address' => ($data['no_physical_address'] ?? $listing->no_physical_address)
                ? null
                : ($data['address'] ?? $listing->address),
            'website' => $data['website'] ?? $listing->website,
            'google_business_url' => $data['google_business_url'] ?? $listing->google_business_url,
            'google_place_id' => $data['google_place_id'] ?? $listing->google_place_id,
        ]);
        // 3-05 contact fields: only when sent, and null clears them.
        foreach (['phone', 'email', 'opening_hours'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field];
                $listing->{$field} = $field === 'opening_hours'
                    ? (is_array($value) && $value !== [] ? OpeningHours::clean($value, (int) config('gocha.business_extraction.max_hours_entries', 21)) : null)
                    : (is_string($value) && trim($value) !== '' ? trim($value) : null);
            }
        }
        $listing->save();

        return $listing->fresh();
    }

    public function saveDraft(BusinessListing $listing, array $data): BusinessListing
    {
        return DB::transaction(function () use ($listing, $data) {
            $locked = $this->lockedRow($listing);
            $this->updateLocked($locked, $data);

            if ($locked->status !== BusinessListingStatus::PENDING_REVIEW) {
                $locked->forceFill([
                    'status' => BusinessListingStatus::DRAFT,
                    'submitted_at' => null,
                    'rejection_reason' => null,
                ])->save();
            }

            return $locked->fresh();
        });
    }

    public function submitForReview(BusinessListing $listing): BusinessListing
    {
        return DB::transaction(fn () => $this->submitLocked($this->lockedRow($listing)));
    }

    private function submitLocked(BusinessListing $listing): BusinessListing
    {
        if ($listing->status === BusinessListingStatus::SUSPENDED) {
            throw ValidationException::withMessages([
                'listing' => [self::SUSPENDED_MESSAGE],
            ]);
        }

        if ($listing->status === BusinessListingStatus::PENDING_REVIEW) {
            throw ValidationException::withMessages([
                'listing' => ['This listing is already pending review.'],
            ]);
        }

        if ($listing->status === BusinessListingStatus::APPROVED) {
            throw ValidationException::withMessages([
                'listing' => ['Approved listings are already live. Unpublish first to edit.'],
            ]);
        }

        $listing->forceFill([
            'status' => BusinessListingStatus::PENDING_REVIEW,
            'submitted_at' => now(),
            'rejection_reason' => null,
        ])->save();

        return $listing->fresh();
    }

    public function unpublish(BusinessListing $listing): BusinessListing
    {
        // Check and write on the locked row: a stale `approved` must never
        // overwrite a suspension an admin made meanwhile (3-17).
        return DB::transaction(function () use ($listing) {
            $locked = $this->lockedRow($listing);
            if ($locked->status !== BusinessListingStatus::APPROVED) {
                throw ValidationException::withMessages([
                    'listing' => [$locked->status === BusinessListingStatus::SUSPENDED
                        ? self::SUSPENDED_MESSAGE
                        : 'Only live listings can be unpublished.'],
                ]);
            }

            $locked->forceFill([
                'status' => BusinessListingStatus::UNPUBLISHED,
            ])->save();

            return $locked->fresh();
        });
    }

    public function delete(BusinessListing $listing): void
    {
        // Catalog rows go with the database cascade; their photos do not.
        app(CatalogService::class)->deletePhotosFor($listing);
        // AI draft uploads are on the private disk (3-05); their rows cascade too.
        app(BusinessDraftService::class)->deleteUploadFilesFor([$listing->id]);
        app(BusinessPhotoService::class)->deleteFilesFor($listing);

        foreach (['cover_photo_path', 'logo_photo_path'] as $column) {
            if ($listing->{$column}) {
                Storage::disk('public')->delete($listing->{$column});
            }
        }

        // Read before the transaction: no plain read may come before the
        // locks inside it (CommerceService::settleBusinessDeletion).
        $chatIds = Conversation::query()->where('business_listing_id', $listing->id)->orderBy('id')->pluck('id');
        $verificationPaths = VerificationSubmission::query()
            ->where('business_listing_id', $listing->id)
            ->pluck('document_path')
            ->filter(fn ($path) => is_string($path) && PrivateMedia::isVerificationPath($path))
            ->values()
            ->all();

        DB::transaction(function () use ($listing, $chatIds) {
            // The business's chats first, then its open orders and
            // reservations are cancelled by the system (refund requested where
            // paid): nobody could move them once the business is gone
            // (docs/design/orders.md section 9).
            foreach ($chatIds as $id) {
                Conversation::query()->whereKey($id)->lockForUpdate()->first(['id']);
            }
            app(CommerceService::class)->settleBusinessDeletion($listing);

            $listing->delete();
        });

        // The verification rows cascade with the listing; their documents do
        // not. Removed after the commit, like account deletion does.
        app(PrivateMedia::class)->delete($verificationPaths);
    }

    public function storeCoverPhoto(BusinessListing $listing, string $contents, string $extension): BusinessListing
    {
        if (! $this->canEdit($listing)) {
            throw ValidationException::withMessages([
                'cover' => ['Cover photo cannot be changed while the listing is under review.'],
            ]);
        }

        if ($listing->cover_photo_path) {
            Storage::disk('public')->delete($listing->cover_photo_path);
        }

        $path = 'business-covers/'.$listing->id.'-'.Str::random(8).'.'.$extension;
        Storage::disk('public')->put($path, $contents);

        $listing->forceFill(['cover_photo_path' => $path])->save();
        // The owner's latest choice shows: a new single cover replaces a gallery cover (3-07).
        app(BusinessPhotoService::class)->clearCover($listing);

        return $listing->fresh();
    }

    public function storeLogoPhoto(BusinessListing $listing, string $contents, string $extension): BusinessListing
    {
        if (! $this->canEdit($listing)) {
            throw ValidationException::withMessages([
                'logo' => ['Logo cannot be changed while the listing is under review.'],
            ]);
        }

        if ($listing->logo_photo_path) {
            Storage::disk('public')->delete($listing->logo_photo_path);
        }

        $path = 'business-logos/'.$listing->id.'-'.Str::random(8).'.'.$extension;
        Storage::disk('public')->put($path, $contents);

        $listing->forceFill(['logo_photo_path' => $path])->save();

        return $listing->fresh();
    }

    public function submit(User $user, array $data): BusinessListing
    {
        return $this->create($user, $data, true);
    }

    /**
     * Approve and reject (the web admin and the app's /api/admin) run on the
     * locked row, so the suspension check and the write are one step: a
     * suspension made meanwhile is seen and refused, never overwritten.
     */
    public function approve(BusinessListing $listing, User $admin): BusinessListing
    {
        return DB::transaction(function () use ($listing, $admin) {
            $locked = $this->lockedRow($listing);
            $this->refuseIfSuspended($locked);

            $locked->forceFill([
                'status' => BusinessListingStatus::APPROVED,
                'reviewed_at' => now(),
                'reviewed_by_user_id' => $admin->id,
                'rejection_reason' => null,
            ])->save();

            return $locked->fresh();
        });
    }

    public function reject(BusinessListing $listing, User $admin, string $reason): BusinessListing
    {
        return DB::transaction(function () use ($listing, $admin, $reason) {
            $locked = $this->lockedRow($listing);
            $this->refuseIfSuspended($locked);

            $locked->forceFill([
                'status' => BusinessListingStatus::REJECTED,
                'reviewed_at' => now(),
                'reviewed_by_user_id' => $admin->id,
                'rejection_reason' => $reason,
            ])->save();

            return $locked->fresh();
        });
    }

    /**
     * Admin suspension (3-17). Only a live listing can be suspended. The
     * listing disappears from every public path at once (they all check for
     * `approved`); open orders and reservations stay with the owner
     * (docs/design/admin.md section 10). Runs on the locked row so two
     * admins cannot interleave.
     *
     * @return array{before: string, listing: BusinessListing}
     */
    public function suspend(BusinessListing $listing, User $admin, string $reason): array
    {
        return DB::transaction(function () use ($listing, $admin, $reason) {
            $locked = BusinessListing::query()->whereKey($listing->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== BusinessListingStatus::APPROVED) {
                throw ValidationException::withMessages([
                    'listing' => ['Only a live listing can be suspended.'],
                ]);
            }

            $before = $locked->status;
            $locked->forceFill([
                'status' => BusinessListingStatus::SUSPENDED,
                'suspended_at' => now(),
                'suspended_by_user_id' => $admin->id,
                'suspension_reason' => $reason,
            ])->save();

            return ['before' => $before, 'listing' => $locked->fresh()];
        });
    }

    /** Back to live. Only from `suspended`. */
    public function unsuspend(BusinessListing $listing, User $admin): BusinessListing
    {
        return DB::transaction(function () use ($listing, $admin) {
            $locked = BusinessListing::query()->whereKey($listing->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== BusinessListingStatus::SUSPENDED) {
                throw ValidationException::withMessages([
                    'listing' => ['This listing is not suspended.'],
                ]);
            }

            $locked->forceFill([
                'status' => BusinessListingStatus::APPROVED,
                'suspended_at' => null,
                'suspended_by_user_id' => null,
                'suspension_reason' => null,
                'reviewed_at' => now(),
                'reviewed_by_user_id' => $admin->id,
            ])->save();

            return $locked->fresh();
        });
    }

    /** The listing's row, read again under a row lock (call inside a transaction). */
    private function lockedRow(BusinessListing $listing): BusinessListing
    {
        return BusinessListing::query()->whereKey($listing->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Approve and reject never lift a suspension: only unsuspend does (the API
     * path included). Pass the locked row (lockedRow), never a model read earlier.
     */
    private function refuseIfSuspended(BusinessListing $listing): void
    {
        if ($listing->status === BusinessListingStatus::SUSPENDED) {
            throw ValidationException::withMessages([
                'listing' => ['This listing is suspended. Unsuspend it first.'],
            ]);
        }
    }

    public function attachContactEmail(User $user, string $email): void
    {
        $email = Str::lower(trim($email));

        if ($user->email === $email) {
            return;
        }

        if (User::query()->where('email', $email)->where('id', '!=', $user->id)->exists()) {
            throw ValidationException::withMessages([
                'email' => ['That email is already linked to another account.'],
            ]);
        }

        $user->forceFill([
            'email' => $email,
            'email_verified_at' => null,
        ])->save();
    }

    public function attachContactPhone(User $user, string $phone): void
    {
        $normalized = preg_replace('/\D+/', '', $phone) ?? '';
        $e164 = '+'.$normalized;

        if ($user->phone === $e164) {
            return;
        }

        if (User::query()->where('phone', $e164)->where('id', '!=', $user->id)->exists()) {
            throw ValidationException::withMessages([
                'phone' => ['That phone number is already linked to another account.'],
            ]);
        }

        $user->forceFill([
            'phone' => $e164,
            'phone_verified_at' => null,
        ])->save();
    }

    private function canEdit(BusinessListing $listing): bool
    {
        return ! in_array($listing->status, BusinessListingStatus::lockedForOwner(), true);
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        if ($base === '') {
            $base = 'business';
        }

        $slug = $base;
        $suffix = 1;

        while (BusinessListing::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
