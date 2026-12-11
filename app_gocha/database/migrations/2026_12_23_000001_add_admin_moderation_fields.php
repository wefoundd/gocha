<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admin pages (3-17, docs/design/admin.md section 10): suspending a business,
 * disabling a user, and closing a report with a note. Only new nullable
 * columns: nothing existing changes and shipped builds read none of them.
 *
 * `business_listings.status` is a string(32), so the new `suspended` value
 * needs no change to the column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_listings', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable()->after('rejection_reason');
            $table->foreignId('suspended_by_user_id')->nullable()->after('suspended_at')
                ->constrained('users')->nullOnDelete();
            $table->text('suspension_reason')->nullable()->after('suspended_by_user_id');
        });

        Schema::table('users', function (Blueprint $table) {
            // Set: the person cannot sign in and every token was revoked.
            $table->timestamp('disabled_at')->nullable();
            $table->foreignId('disabled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('disabled_reason')->nullable();
        });

        Schema::table('content_reports', function (Blueprint $table) {
            // `status` gains `dismissed` (string(16), no change needed).
            $table->text('resolution_note')->nullable()->after('resolved_at');
        });
    }

    public function down(): void
    {
        Schema::table('content_reports', function (Blueprint $table) {
            $table->dropColumn('resolution_note');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('disabled_by_user_id');
            $table->dropColumn(['disabled_at', 'disabled_reason']);
        });

        Schema::table('business_listings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('suspended_by_user_id');
            $table->dropColumn(['suspended_at', 'suspension_reason']);
        });
    }
};
