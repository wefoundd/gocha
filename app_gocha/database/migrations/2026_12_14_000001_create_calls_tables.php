<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Calls (1B-02, docs/design/calls-backend.md).
 *
 * MariaDB has no partial unique indexes, so "one live call per conversation"
 * and "one live call per user" are each a nullable column that holds the id
 * only while the call is live and is NULL afterwards. A unique index allows
 * any number of NULLs on MariaDB, MySQL and SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('calls')) {
            Schema::create('calls', function (Blueprint $table) {
                $table->id();
                $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
                $table->foreignId('initiator_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('kind', 8);
                $table->string('state', 16);
                $table->string('end_reason', 24)->nullable();
                // Random, never shown in lists or events; only handed out with a join token.
                $table->string('room_name', 64);
                // = conversation_id while ringing or active, NULL once the call is over.
                $table->unsignedBigInteger('active_conversation_id')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('answered_at')->nullable();
                $table->timestamp('ended_at')->nullable();
                $table->timestamps();

                $table->unique('room_name', 'calls_room_name_unique');
                $table->unique('active_conversation_id', 'calls_active_conversation_unique');
                $table->index(['conversation_id', 'id'], 'calls_conversation_id_index');
                // The ring-timeout sweep reads live calls by start time.
                $table->index(['state', 'started_at'], 'calls_state_started_index');
            });
        }

        if (! Schema::hasTable('call_participants')) {
            Schema::create('call_participants', function (Blueprint $table) {
                $table->id();
                $table->foreignId('call_id')->constrained('calls')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('state', 16);
                // Why a participant missed the call: busy, timeout, cancelled, ended.
                $table->string('reason', 16)->nullable();
                // = user_id while this user is in the call (accepted and the call is live).
                $table->unsignedBigInteger('active_user_id')->nullable();
                // The device that accepted: "device:<id>", "token:<id>" or "session".
                $table->string('accepted_device', 140)->nullable();
                $table->timestamp('joined_at')->nullable();
                $table->timestamp('left_at')->nullable();
                // The provider's session of this user's current visit to the room
                // (LiveKit participant.sid). Only its own participant_left counts.
                $table->string('provider_session_id', 64)->nullable();
                // When the provider said that session left; cleared by a new join.
                // The user leaves the call when the reconnect grace passes first.
                $table->timestamp('provider_left_at')->nullable();
                $table->timestamps();

                $table->unique(['call_id', 'user_id'], 'call_participants_call_user_unique');
                $table->unique('active_user_id', 'call_participants_active_user_unique');
                // Call history of one user, newest first.
                $table->index(['user_id', 'call_id'], 'call_participants_user_call_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('call_participants');
        Schema::dropIfExists('calls');
    }
};
