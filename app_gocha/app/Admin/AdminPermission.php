<?php

namespace App\Admin;

/**
 * Everything an admin page or action can require. The role map below is the
 * only place that decides who may do what (docs/design/admin.md, "Roles").
 * A permission missing from a role's list is refused.
 */
final class AdminPermission
{
    public const DASHBOARD_VIEW = 'dashboard.view';

    /** The signed-in admin's own password and recovery codes. */
    public const ACCOUNT_SELF = 'account.self';

    public const REPORTS_VIEW = 'reports.view';

    public const REPORTS_HANDLE = 'reports.handle';

    public const USERS_VIEW = 'users.view';

    /** Turn a Gocha user off and on (3-17: admin only). */
    public const USERS_DISABLE = 'users.disable';

    public const BUSINESSES_VIEW = 'businesses.view';

    /** Approve, reject or suspend a business. */
    public const BUSINESSES_MANAGE = 'businesses.manage';

    /** See verification requests and their private documents. */
    public const VERIFICATIONS_VIEW = 'verifications.view';

    public const VERIFICATIONS_MANAGE = 'verifications.manage';

    public const FEES_VIEW = 'fees.view';

    public const FEES_MANAGE = 'fees.manage';

    public const ORDERS_VIEW = 'orders.view';

    public const PAYOUTS_VIEW = 'payouts.view';

    public const AUDIT_VIEW = 'audit.view';

    /** The list of web admin sign-ins (3-17). */
    public const ADMINS_VIEW = 'admins.view';

    /** Create, disable, enable a web admin sign-in, or reset its 2FA. */
    public const ADMINS_MANAGE = 'admins.manage';

    /** AI cost page: usage, budgets, circuit breaker, queue depth (4-01). */
    public const AI_VIEW = 'ai.view';

    /** Close the AI circuit breaker by hand. */
    public const AI_MANAGE = 'ai.manage';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_SUPPORT = 'support';

    public const ROLES = [self::ROLE_ADMIN, self::ROLE_SUPPORT];

    /** @var array<string, list<string>> */
    private const MAP = [
        self::ROLE_ADMIN => [
            self::DASHBOARD_VIEW,
            self::ACCOUNT_SELF,
            self::REPORTS_VIEW,
            self::REPORTS_HANDLE,
            self::USERS_VIEW,
            self::USERS_DISABLE,
            self::BUSINESSES_VIEW,
            self::BUSINESSES_MANAGE,
            self::VERIFICATIONS_VIEW,
            self::VERIFICATIONS_MANAGE,
            self::FEES_VIEW,
            self::FEES_MANAGE,
            self::ORDERS_VIEW,
            self::PAYOUTS_VIEW,
            self::AUDIT_VIEW,
            self::ADMINS_VIEW,
            self::ADMINS_MANAGE,
            self::AI_VIEW,
            self::AI_MANAGE,
        ],
        // Support works on reports and looks users up. Disabling a user is admin only (3-17).
        self::ROLE_SUPPORT => [
            self::DASHBOARD_VIEW,
            self::ACCOUNT_SELF,
            self::REPORTS_VIEW,
            self::REPORTS_HANDLE,
            self::USERS_VIEW,
        ],
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return self::MAP[self::ROLE_ADMIN];
    }

    /** @return list<string> */
    public static function forRole(?string $role): array
    {
        return self::MAP[$role] ?? [];
    }

    public static function allows(?string $role, string $permission): bool
    {
        return in_array($permission, self::forRole($role), true);
    }

    public static function exists(string $permission): bool
    {
        return in_array($permission, self::all(), true);
    }
}
