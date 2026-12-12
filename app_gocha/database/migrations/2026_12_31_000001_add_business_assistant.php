<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 4-10 business assistant (docs/design/ai-pipeline.md section 18).
 *
 * - `business_listings.assistant_enabled`: the owner's per-business switch,
 *   default off. Changed only by the owner (POST .../assistant).
 * - `messages.sender_kind`: NULL for a message a person wrote; a value
 *   (`business_assistant`) for a message the server wrote on someone's behalf.
 *   The automated mark lives in data, not in the text, so every rule that
 *   counts "the owner replied" can leave these out. Nullable and added at the
 *   end: an instant change on MariaDB 10.11, no table rewrite.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_listings', function (Blueprint $table) {
            $table->boolean('assistant_enabled')->default(false);
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->string('sender_kind', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('sender_kind');
        });

        Schema::table('business_listings', function (Blueprint $table) {
            $table->dropColumn('assistant_enabled');
        });
    }
};
