<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 4-02: which AI consent scope a user agreed to, and when
 * (docs/design/ai-consent.md). Everyone who has AI on today agreed to the
 * first wording (version 1: translation, Catch Up, Gocha AI), so they are
 * backfilled to 1 with the time of that choice. Nobody is moved to a newer
 * version by a migration: that takes the user's own tap.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedSmallInteger('ai_consent_version')->nullable();
            $table->timestamp('ai_consent_version_agreed_at')->nullable();
            // The newest version the user answered "Not now" to; the sheet is not shown again for it.
            $table->unsignedSmallInteger('ai_consent_reask_deferred_version')->nullable();
        });

        DB::table('users')
            ->where('ai_features_enabled', true)
            ->whereNull('ai_consent_version')
            ->update([
                'ai_consent_version' => 1,
                'ai_consent_version_agreed_at' => DB::raw('ai_consent_decided_at'),
            ]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['ai_consent_version', 'ai_consent_version_agreed_at', 'ai_consent_reask_deferred_version']);
        });
    }
};
