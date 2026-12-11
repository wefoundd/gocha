<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business conversations (3-02). A customer's chat with a business is a `dm`
 * between the customer and the listing's owner, kept apart from any personal
 * chat the two already have:
 * - `is_business` marks the thread for good (it stays a business thread even
 *   if the listing is deleted later);
 * - `business_listing_id` points at the listing while it exists;
 * - `created_by_user_id` is the customer. One thread per (listing, customer),
 *   enforced by the unique index so a double tap cannot open two.
 * Existing rows are untouched (is_business false, listing null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->boolean('is_business')->default(false)->after('type');
            $table->foreignId('business_listing_id')
                ->nullable()
                ->after('is_business')
                ->constrained('business_listings')
                ->nullOnDelete();
            $table->unique(['business_listing_id', 'created_by_user_id'], 'conversations_business_customer_unique');
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropUnique('conversations_business_customer_unique');
            $table->dropConstrainedForeignId('business_listing_id');
            $table->dropColumn('is_business');
        });
    }
};
