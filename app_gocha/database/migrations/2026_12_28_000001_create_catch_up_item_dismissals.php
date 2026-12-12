<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 4-06: Catch Up items a reader dismissed. One row per reader, message and
 * signal (question, promise, deadline, or the kind for an item without a
 * signal), so a brief that is written again and finds the same thing does not
 * bring it back. Ids only, no text.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catch_up_item_dismissals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();
            $table->string('signal', 20);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['user_id', 'message_id', 'signal']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catch_up_item_dismissals');
    }
};
