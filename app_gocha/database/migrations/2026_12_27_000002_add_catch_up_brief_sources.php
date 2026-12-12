<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 4-05 review (PR #118): what each Catch Up brief was written from.
 *
 * - `source_message_ids`: the ids of the messages in the brief's prompt. The
 *   overall summary is only shown while every one of them is still visible to
 *   the reader (not deleted for everyone, not hidden, sender not blocked,
 *   sender still allows Catch Up).
 * - `source_hash`: sha256 of those messages as the prompt showed them (ref and
 *   text, voice-note transcripts included). A brief is written again only when
 *   this changes, so a transcript row that only got a translation costs nothing.
 *
 * Both NULL on older briefs, which keep the earlier "newest message" rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catch_up_briefs', function (Blueprint $table) {
            $table->json('source_message_ids')->nullable()->after('source_message_id');
            $table->string('source_hash', 64)->nullable()->after('source_message_ids');
        });
    }

    public function down(): void
    {
        Schema::table('catch_up_briefs', function (Blueprint $table) {
            $table->dropColumn(['source_message_ids', 'source_hash']);
        });
    }
};
