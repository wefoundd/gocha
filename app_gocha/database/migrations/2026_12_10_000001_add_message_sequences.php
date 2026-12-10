<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-conversation message sequence (docs/design/realtime.md, section 4).
 *
 * Production data migration. Every step checks before it acts, so a run that
 * stops half way can simply be run again. A message that already has a
 * sequence is never renumbered. Rehearse on staging before running live.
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

        $this->backfill();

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

    private function backfill(): void
    {
        DB::table('conversations')
            ->select('id')
            ->orderBy('id')
            ->chunkById(200, function ($conversations) {
                foreach ($conversations as $conversation) {
                    $this->backfillConversation((int) $conversation->id);
                }
            });
    }

    private function backfillConversation(int $conversationId): void
    {
        DB::transaction(function () use ($conversationId) {
            // Same lock a sender takes, so a message sent during the migration waits here.
            DB::table('conversations')->where('id', $conversationId)->lockForUpdate()->first();

            $next = (int) DB::table('messages')
                ->where('conversation_id', $conversationId)
                ->max('sequence');

            // Insert order. Existing sequences are kept; unnumbered rows are appended.
            $ids = DB::table('messages')
                ->where('conversation_id', $conversationId)
                ->whereNull('sequence')
                ->orderBy('id')
                ->pluck('id');

            foreach ($ids as $id) {
                $next++;
                DB::table('messages')->where('id', $id)->update(['sequence' => $next]);
            }

            // Never move the counter backwards.
            DB::table('conversations')
                ->where('id', $conversationId)
                ->where('message_sequence', '<', $next)
                ->update(['message_sequence' => $next]);
        });
    }
};
