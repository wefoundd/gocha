<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Voice-note transcripts (2-08, docs/design/transcription.md). A table of its
 * own, not message metadata, so nothing that reads a message body or metadata
 * (push previews, list previews, Catch Up, broadcast copies) can pick one up.
 * The row goes with its message (cascade) and is deleted with "delete for
 * everyone". Text and translations are encrypted at rest.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('message_transcripts')) {
            return;
        }

        Schema::create('message_transcripts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->unique()->constrained()->cascadeOnDelete();
            // pending | processing | done | failed | unavailable
            $table->string('status', 16);
            // longText: encryption and JSON escaping can outgrow TEXT (64 KB) under strict MariaDB.
            $table->longText('text')->nullable();
            $table->string('language', 12)->nullable();
            // {lang: text}, made ahead by the job for the audience's languages.
            $table->longText('translations')->nullable();
            // A short code only (budget, error, disabled...). Never content.
            $table->string('reason', 32)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_transcripts');
    }
};
