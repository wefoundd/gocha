<?php

namespace App\Admin;

use App\Models\AdminAccount;
use Illuminate\Support\Facades\Route;

/**
 * The admin menu and the dashboard links. A page appears for an admin only
 * when the role holds its permission, and is shown as "not built yet" until
 * its route exists.
 */
final class AdminNav
{
    /** @var list<array{label: string, route: string, permission: string, about: string}> */
    private const PAGES = [
        ['label' => 'Reports', 'route' => 'admin.reports', 'permission' => AdminPermission::REPORTS_VIEW, 'about' => 'Content and user reports'],
        ['label' => 'Users', 'route' => 'admin.users', 'permission' => AdminPermission::USERS_VIEW, 'about' => 'Look up users; admins can disable them'],
        ['label' => 'Businesses', 'route' => 'admin.businesses', 'permission' => AdminPermission::BUSINESSES_VIEW, 'about' => 'Approve, reject, suspend'],
        ['label' => 'Verifications', 'route' => 'admin.verifications', 'permission' => AdminPermission::VERIFICATIONS_VIEW, 'about' => 'Requests and private documents'],
        ['label' => 'Fees', 'route' => 'admin.fees', 'permission' => AdminPermission::FEES_VIEW, 'about' => 'Gocha fee and its history'],
        ['label' => 'Orders', 'route' => 'admin.orders', 'permission' => AdminPermission::ORDERS_VIEW, 'about' => 'Orders and reservations'],
        ['label' => 'Payouts', 'route' => 'admin.payouts', 'permission' => AdminPermission::PAYOUTS_VIEW, 'about' => 'Ledger and Stripe payouts'],
        ['label' => 'Admins', 'route' => 'admin.admins', 'permission' => AdminPermission::ADMINS_VIEW, 'about' => 'Admin sign-ins and their 2FA'],
        ['label' => 'AI costs', 'route' => 'admin.ai', 'permission' => AdminPermission::AI_VIEW, 'about' => 'AI spend, budgets, breaker, queue'],
        ['label' => 'Audit log', 'route' => 'admin.audit', 'permission' => AdminPermission::AUDIT_VIEW, 'about' => 'Every admin action'],
    ];

    /** @return list<array{label: string, route: string, permission: string, about: string, ready: bool}> */
    public static function for(AdminAccount $account): array
    {
        $pages = [];

        foreach (self::PAGES as $page) {
            if ($account->allows($page['permission'])) {
                $pages[] = $page + ['ready' => Route::has($page['route'])];
            }
        }

        return $pages;
    }
}
