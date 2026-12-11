<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 3-14 review fixes (docs/design/payments-stripe.md section 15).
 *
 * - `stripe_events.claim_token`: the request (or replay) that claimed an event
 *   writes its final status only while it still holds the claim.
 * - `business_stripe_accounts.onboarding_refresh_*`: the Account Link refresh
 *   URL is single use and short lived. Only a hash of its nonce is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stripe_events', function (Blueprint $table) {
            $table->char('claim_token', 32)->nullable()->after('claimed_at');
        });

        Schema::table('business_stripe_accounts', function (Blueprint $table) {
            $table->char('onboarding_refresh_hash', 64)->nullable()->after('synced_at');
            $table->dateTime('onboarding_refresh_expires_at')->nullable()->after('onboarding_refresh_hash');
        });
    }

    public function down(): void
    {
        Schema::table('business_stripe_accounts', function (Blueprint $table) {
            $table->dropColumn(['onboarding_refresh_hash', 'onboarding_refresh_expires_at']);
        });

        Schema::table('stripe_events', function (Blueprint $table) {
            $table->dropColumn('claim_token');
        });
    }
};
