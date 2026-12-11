<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payments with Stripe Connect (3-14, docs/design/payments-stripe.md). Money
 * columns hold integer minor units; ledger amounts are signed. Stripe records
 * outlive the business and the user (the law requires keeping them), so their
 * links are nullable and set to NULL on delete. No card data is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_stripe_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_listing_id')->nullable()->unique()->constrained('business_listings')->nullOnDelete();
            $table->string('stripe_account_id', 64)->unique();
            // Raised when a disconnected business connects again: part of the
            // account-creation idempotency key.
            $table->unsignedSmallInteger('generation')->default(0);
            $table->char('country', 2);
            $table->char('default_currency', 3)->nullable();
            $table->boolean('charges_enabled')->default(false);
            $table->boolean('payouts_enabled')->default(false);
            $table->boolean('details_submitted')->default(false);
            $table->json('requirements')->nullable();
            $table->string('disabled_reason', 96)->nullable();
            $table->dateTime('current_deadline')->nullable();
            $table->boolean('livemode')->default(false);
            $table->dateTime('payment_domain_registered_at')->nullable();
            $table->dateTime('disconnected_at')->nullable();
            $table->dateTime('synced_at')->nullable();
            $table->timestamps();
        });

        // History: the newest row is the current setting. Applies to new orders only.
        Schema::create('platform_fee_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('fee_bps');
            $table->boolean('refund_returns_fee');
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('effective_at');
            $table->dateTime('created_at');
        });

        Schema::table('orders', function (Blueprint $table) {
            // Copied at creation with fee_bps / fee_minor, never changed after.
            $table->boolean('fee_refundable')->nullable()->after('fee_minor');
            $table->string('stripe_account_id', 64)->nullable()->after('payment_intent_id');
            $table->string('charge_id', 64)->nullable()->after('stripe_account_id');
            $table->string('application_fee_id', 64)->nullable()->after('charge_id');
            // A Stripe decline code, never a message.
            $table->string('last_payment_error', 64)->nullable()->after('application_fee_id');

            $table->index('charge_id');
            $table->index('stripe_account_id');
        });

        Schema::create('order_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            // 1, 2, 3... per order: the `n` of the Stripe idempotency key
            // `gocha:order:{id}:refund:{n}`.
            $table->unsignedInteger('seq');
            $table->string('stripe_refund_id', 64)->nullable()->unique();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 16);
            // system (3-10 asked for it), business (the owner), dashboard (made in Stripe).
            $table->string('source', 16);
            $table->boolean('refund_application_fee')->default(false);
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->string('failure_reason', 64)->nullable();
            $table->dateTime('succeeded_at')->nullable();
            $table->timestamps();

            $table->unique(['order_id', 'seq']);
        });

        Schema::create('order_disputes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('stripe_dispute_id', 64)->unique();
            $table->string('stripe_account_id', 64);
            $table->string('charge_id', 64)->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('reason', 64)->nullable();
            $table->string('status', 32);
            $table->dateTime('evidence_due_by')->nullable();
            $table->dateTime('funds_withdrawn_at')->nullable();
            $table->dateTime('funds_reinstated_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stripe_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_listing_id')->nullable()->constrained('business_listings')->nullOnDelete();
            $table->string('stripe_account_id', 64);
            $table->string('stripe_payout_id', 64)->unique();
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 24);
            $table->dateTime('arrival_date')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->dateTime('stripe_created_at')->nullable();
            $table->timestamps();

            $table->index(['stripe_account_id', 'id']);
        });

        // Every verified webhook event, by id, before it is handled. No payload
        // is kept: handlers read the object again from Stripe.
        Schema::create('stripe_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id', 128)->unique();
            $table->string('scope', 16);
            $table->string('type', 96);
            $table->string('stripe_account_id', 64)->nullable();
            $table->string('object_id', 128)->nullable();
            $table->boolean('livemode');
            $table->string('status', 16);
            $table->string('outcome', 64)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error', 191)->nullable();
            $table->dateTime('claimed_at')->nullable();
            $table->dateTime('processed_at')->nullable();
            $table->dateTime('stripe_created_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);
        });

        // One row per Stripe balance transaction on a business's account.
        Schema::create('payment_ledger', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('business_listing_id')->nullable()->constrained('business_listings')->nullOnDelete();
            $table->string('stripe_account_id', 64);
            $table->string('entry_type', 24);
            $table->char('currency', 3);
            $table->bigInteger('gross_minor');
            // As Stripe reports them in fee_details; NULL until known. Never computed here.
            $table->bigInteger('gocha_fee_minor')->nullable();
            $table->bigInteger('stripe_fee_minor')->nullable();
            $table->bigInteger('net_minor');
            $table->string('stripe_balance_transaction_id', 64)->unique();
            $table->string('stripe_object_id', 64)->nullable();
            $table->dateTime('occurred_at');
            $table->dateTime('reconciled_at')->nullable();
            $table->timestamps();

            $table->index(['stripe_account_id', 'occurred_at']);
            $table->index('order_id');
        });

        Schema::create('payment_reconciliation_issues', function (Blueprint $table) {
            $table->id();
            $table->string('type', 48);
            // sha256 of type + subject: the same problem is one row however often it is seen.
            $table->char('fingerprint', 64)->unique();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('stripe_account_id', 64)->nullable();
            $table->string('stripe_object_id', 64)->nullable();
            // Ids, codes and amounts only.
            $table->json('details')->nullable();
            $table->dateTime('first_seen_at');
            $table->dateTime('last_seen_at');
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reconciliation_issues');
        Schema::dropIfExists('payment_ledger');
        Schema::dropIfExists('stripe_events');
        Schema::dropIfExists('stripe_payouts');
        Schema::dropIfExists('order_disputes');
        Schema::dropIfExists('order_refunds');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['charge_id']);
            $table->dropIndex(['stripe_account_id']);
            $table->dropColumn(['fee_refundable', 'stripe_account_id', 'charge_id', 'application_fee_id', 'last_payment_error']);
        });

        Schema::dropIfExists('platform_fee_settings');
        Schema::dropIfExists('business_stripe_accounts');
    }
};
