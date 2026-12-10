<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Google Places policy only allows storing place_id. Wipe the Google review
 * text that earlier builds cached on business listings.
 *
 * The google_reviews and google_reviews_synced_at columns are kept (empty) so
 * a code rollback to the previous release still works; drop them in a later
 * release once this one has been live for a while.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('business_listings')
            ->where(function ($query) {
                $query->whereNotNull('google_reviews')
                    ->orWhereNotNull('google_reviews_synced_at');
            })
            ->update([
                'google_reviews' => null,
                'google_reviews_synced_at' => null,
            ]);
    }

    public function down(): void
    {
        // Deleted review data cannot be restored, and must not be re-stored.
    }
};
