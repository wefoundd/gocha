<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Push tokens (1A-08, docs/design/push.md). One row per (device, account): a
 * device that holds several accounts has one row for each, usually with the
 * same token, so the token is not unique.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('device_push_tokens')) {
            return;
        }

        Schema::create('device_push_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Chosen by the app at install and kept for the life of the install.
            $table->string('device_id', 128);
            $table->string('platform', 16);
            $table->text('token');
            // sha256 of the token: tokens are too long to index.
            $table->char('token_hash', 64)->index();
            $table->string('app_version', 32)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['device_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_push_tokens');
    }
};
