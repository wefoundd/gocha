<?php

namespace App\Admin\Pages;

use Illuminate\Support\Facades\Schema;

/**
 * Whether the 3-14 payment tables exist yet (docs/design/admin.md section 10).
 *
 * The fee and payouts pages read tables that 3-14 (PR #104) creates. Until
 * that is merged and migrated they show "not installed" instead of failing,
 * so this branch works with or without it.
 */
final class PaymentTables
{
    public const FEES = ['platform_fee_settings'];

    public const PAYOUTS = ['payment_ledger', 'stripe_payouts', 'business_stripe_accounts', 'payment_reconciliation_issues'];

    /** @param  list<string>  $tables */
    public static function exist(array $tables): bool
    {
        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }

        return true;
    }
}
