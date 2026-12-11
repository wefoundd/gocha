<?php

namespace App\Policies;

use App\Models\BusinessListing;
use App\Models\User;

/**
 * Who may change a business listing's catalog (3-09) and photos (3-07). Only
 * the owner; staff accounts do not exist yet (PLAN 3-02). Admin status gives
 * no rights here. A refusal renders as 403 FORBIDDEN (Exceptions\Handler).
 */
class BusinessListingPolicy
{
    public function manageCatalog(User $user, BusinessListing $listing): bool
    {
        return (int) $listing->owner_user_id === (int) $user->id;
    }

    /**
     * AI business drafts and their uploads (3-05): the owner only, like the
     * catalog. Admin status gives nothing extra.
     */
    public function manageDraft(User $user, BusinessListing $listing): bool
    {
        return (int) $listing->owner_user_id === (int) $user->id;
    }

    public function managePhotos(User $user, BusinessListing $listing): bool
    {
        return (int) $listing->owner_user_id === (int) $user->id;
    }
}
