<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-user, per-conversation chat flags (1A-09): muted, hidden, locked. They
 * live on the participant row so push (1A-08) reads them with the audience
 * and they disappear with the membership. No PIN is stored: the chat lock PIN
 * stays on the device.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_participants', function (Blueprint $table) {
            if (! Schema::hasColumn('conversation_participants', 'is_muted')) {
                $table->boolean('is_muted')->default(false);
            }
            if (! Schema::hasColumn('conversation_participants', 'muted_until')) {
                $table->timestamp('muted_until')->nullable();
            }
            if (! Schema::hasColumn('conversation_participants', 'is_hidden')) {
                $table->boolean('is_hidden')->default(false);
            }
            if (! Schema::hasColumn('conversation_participants', 'is_locked')) {
                $table->boolean('is_locked')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('conversation_participants', function (Blueprint $table) {
            $table->dropColumn(['is_muted', 'muted_until', 'is_hidden', 'is_locked']);
        });
    }
};
