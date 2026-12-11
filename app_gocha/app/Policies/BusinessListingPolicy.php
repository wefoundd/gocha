<?php

namespace App\Policies;

use App\Models\BusinessListing;
use App\Models\User;

/**
 * Who may change a business listing's catalog (3-09). Only the owner; staff
 * accounts do not exist yet (PLAN 3-02). Admin status gives no catalog rights.
 * A refusal renders as 403 FORBIDDEN (Exceptions\Handler).
 */
class BusinessListingPolicy
{
    public function manageCatalog(User $user, BusinessListing $listing): bool
    {
        return (int) $listing->owner_user_id === (int) $user->id;
    }
}
