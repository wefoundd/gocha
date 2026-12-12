<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 4-07: the reply options suggested to one reader for one chat (docs/design/
 * ai-pipeline.md section 17). A cache: one row per reader and chat, written
 * for the unanswered question `message_id`; `source_hash` covers what the
 * prompt held and the newest message the reader could see. `options` is model output made from other people's messages, so
 * the row is deleted with them (consent withdrawal, account deletion, delete
 * for everyone) and by cascade.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suggested_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            // The question these options answer.
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();
            $table->char('source_hash', 64);
            $table->string('language', 8);
            $table->json('options');
            $table->timestamp('generated_at')->nullable();
            // Hiding the chips and the one-call-per-minute brake are cache markers, not
            // columns: this row is deleted by purges and deletes for everyone, and they
            // must outlive it (SuggestedReplyService::dismissalKey, lastGenerationKey).

            $table->unique(['user_id', 'conversation_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suggested_replies');
    }
};
