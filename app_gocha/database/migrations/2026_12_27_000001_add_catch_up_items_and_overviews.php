<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 4-05 Catch Up upgrade.
 *
 * - `catch_up_briefs.items`: the brief's "needs attention" and "follow up"
 *   items, `[{kind, reason, messageId}]`. NULL on briefs written before 4-05
 *   (their `attention` strings are shown as before).
 * - `catch_up_overviews`: one overall summary per reader, written from that
 *   reader's per-chat summaries (never from raw messages).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catch_up_briefs', function (Blueprint $table) {
            $table->json('items')->nullable()->after('plans');
        });

        Schema::create('catch_up_overviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('summary');
            // sha256 of the briefs it was written from (ids and times): unchanged = no new call.
            $table->string('source_fingerprint', 64);
            $table->unsignedSmallInteger('conversation_count')->default(0);
            $table->timestamp('generated_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catch_up_overviews');

        Schema::table('catch_up_briefs', function (Blueprint $table) {
            $table->dropColumn('items');
        });
    }
};
