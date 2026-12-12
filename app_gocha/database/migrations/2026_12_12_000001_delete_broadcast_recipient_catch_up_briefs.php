<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Privacy fix: a broadcast list is only open to its owner
 * (Conversation::scopeListedFor), but the Catch Up sweep wrote a brief for
 * every participant row, so recipients got a summary of a list they cannot
 * see. The generator no longer does; this deletes the briefs already written.
 *
 * Only deletes rows, so it is safe to run again and has nothing to undo.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('catch_up_briefs')
            ->whereExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('conversations')
                ->whereColumn('conversations.id', 'catch_up_briefs.conversation_id')
                ->where('conversations.type', 'broadcast')
                ->where(fn ($owner) => $owner
                    ->whereNull('conversations.created_by_user_id')
                    ->orWhereColumn('conversations.created_by_user_id', '!=', 'catch_up_briefs.user_id')))
            ->delete();
    }

    public function down(): void
    {
        // Deleted summaries are not restored; the owner's are untouched.
    }
};
