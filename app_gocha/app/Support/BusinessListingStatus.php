<?php

namespace App\Support;

final class BusinessListingStatus
{
    public const DRAFT = 'draft';

    public const PENDING_REVIEW = 'pending_review';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const UNPUBLISHED = 'unpublished';

    /**
     * Set by an admin (3-17). Hidden from Discover, no new chats, messages from
     * customers, orders or reservations: every public path checks for
     * `approved`. Open orders and reservations stay with the owner. Only an
     * admin leaves this state (unsuspend → approved).
     */
    public const SUSPENDED = 'suspended';

    public static function all(): array
    {
        return [self::DRAFT, self::PENDING_REVIEW, self::APPROVED, self::REJECTED, self::UNPUBLISHED, self::SUSPENDED];
    }

    public static function publicStatuses(): array
    {
        return [self::APPROVED];
    }

    /**
     * The owner cannot edit, save as draft, submit or apply an AI draft in
     * these states: under review, live, or suspended by an admin.
     *
     * @return list<string>
     */
    public static function lockedForOwner(): array
    {
        return [self::PENDING_REVIEW, self::APPROVED, self::SUSPENDED];
    }
}
