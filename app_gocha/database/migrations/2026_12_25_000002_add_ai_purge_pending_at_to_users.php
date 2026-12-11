<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 4-02 review (M1): a durable "the deletion of this person's AI-derived data
 * has not finished" marker (docs/design/ai-consent.md section 6). Set in the
 * same save that turns AI off, cleared by a purge that succeeded, and retried
 * by `gocha:ai-consent-purge-retry` while it is set. Null for everyone on deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('ai_purge_pending_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['ai_purge_pending_at']);
            $table->dropColumn('ai_purge_pending_at');
        });
    }
};
