<?php

namespace App\Services\GochaAi\Ordering;

use App\Models\BusinessListing;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Business\BusinessDirectory;
use App\Support\BusinessListingStatus;
use Illuminate\Database\Eloquent\Builder;

/**
 * The businesses the ordering tools may show a person (4-09): the public
 * directory (approved only: never a draft, pending, rejected, unpublished or
 * suspended listing), minus the person's own businesses and those whose owner
 * blocked them or whom they blocked. That is the set
 * BusinessListingPolicy::placeOrder lets them buy from.
 */
final class OrderingBusinesses
{
    public function __construct(private BusinessDirectory $directory)
    {
    }

    /**
     * @return Builder<BusinessListing>
     */
    public function query(User $user, string $search = '', ?string $category = null): Builder
    {
        $hidden = array_values(array_unique([(int) $user->id, ...array_map('intval', UserBlock::hiddenUserIdsFor((int) $user->id))]));

        return $this->directory->query($search, $category)->whereNotIn('owner_user_id', $hidden);
    }

    public function find(User $user, int $businessId): ?BusinessListing
    {
        $business = BusinessListing::query()->whereKey($businessId)->first();
        if (
            ! $business
            || $business->status !== BusinessListingStatus::APPROVED
            || $user->cannot('placeOrder', $business)
        ) {
            return null;
        }

        return $business;
    }
}
