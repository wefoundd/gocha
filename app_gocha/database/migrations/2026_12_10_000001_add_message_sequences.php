<?php

use App\Services\Chat\MessageSequencer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-conversation message sequence (docs/design/realtime.md, section 4).
 *
 * Production data migration. Every step checks before it acts, so a run that
 * stops half way can simply be run again. Rehearse on staging before running
 * live. The numbering itself is MessageSequencer::resequence(), the same code
 * as `php artisan gocha:messages-resequence`.
 */
return new class extends Migration
{
    private const INDEX = 'messages_conversation_sequence_unique';

    public function up(): void
    {
        if (! Schema::hasColumn('conversations', 'message_sequence')) {
            Schema::table('conversations', function (Blueprint $table) {
                $table->unsignedBigInteger('message_sequence')->default(0);
            });
        }

        if (! Schema::hasColumn('messages', 'sequence')) {
            Schema::table('messages', function (Blueprint $table) {
                // Nullable on purpose: a rollback to older code can still insert rows.
                $table->unsignedBigInteger('sequence')->nullable();
            });
        }

        // First, in one statement, move every counter past the messages that already
        // exist. A message sent while the backfill is still running then takes a number
        // after the old history instead of 1.
        $count = '(SELECT COUNT(*) FROM messages WHERE messages.conversation_id = conversations.id)';
        DB::update("UPDATE conversations SET message_sequence = {$count} WHERE message_sequence < {$count}");

        // Then number the old rows 1..n in insert order, one conversation at a time.
        app(MessageSequencer::class)->resequenceAll();

        if (! Schema::hasIndex('messages', self::INDEX)) {
            Schema::table('messages', function (Blueprint $table) {
                $table->unique(['conversation_id', 'sequence'], self::INDEX);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('messages', self::INDEX)) {
            Schema::table('messages', function (Blueprint $table) {
                $table->dropUnique(self::INDEX);
            });
        }

        if (Schema::hasColumn('messages', 'sequence')) {
            Schema::table('messages', function (Blueprint $table) {
                $table->dropColumn('sequence');
            });
        }

        if (Schema::hasColumn('conversations', 'message_sequence')) {
            Schema::table('conversations', function (Blueprint $table) {
                $table->dropColumn('message_sequence');
            });
        }
    }
};
