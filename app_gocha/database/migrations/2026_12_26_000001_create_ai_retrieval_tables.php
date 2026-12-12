<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retrieval index (4-03, docs/design/ai-retrieval.md). Portable on purpose:
 * it runs on MariaDB 10.11, on newer versions and on SQLite. The embedding is
 * a packed float32 blob, not a VECTOR column. Those bytes are also what
 * MariaDB 11.7+ expects, so its vector functions read the same column and no
 * second schema is needed to move to the `mariadb_vector` store.
 *
 * No chat text is stored: a chunk is an embedding plus where it came from
 * (message, source, character range). Snippets are read from the original
 * message at query time. No user id is stored as access control either:
 * who may find a chunk is decided at query time from the asker's memberships.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_retrieval_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();
            // Whose content it is: the withdrawal purge deletes by this. Not an access rule.
            $table->unsignedBigInteger('sender_id');
            // body | file_name | transcript
            $table->string('source', 20);
            // Copied from the message (a message's type never changes): the search's type filter.
            $table->string('message_type', 20);
            $table->unsignedSmallInteger('chunk_index')->default(0);
            // The chunk's place in the source text, in characters.
            $table->unsignedInteger('char_start')->default(0);
            $table->unsignedInteger('char_length');
            // Keyed hash of the whole source text: tells an unchanged source from an edited one.
            $table->char('content_hash', 64);
            $table->string('model', 80);
            $table->unsignedSmallInteger('dimensions');
            // Unit-length vector, 4 bytes per dimension, little-endian float32.
            $table->binary('embedding');
            // Copied from the message: the recency pre-filter and date filters use it.
            $table->timestamp('message_created_at')->nullable();
            $table->timestamps();

            // The blob store's candidate query reads only this index: every column it
            // filters on and the order it wants (newest first), then loads the
            // chosen rows' blobs by primary key. Also serves the conversation foreign key.
            $table->index(
                ['conversation_id', 'model', 'dimensions', 'message_created_at', 'id', 'sender_id', 'source', 'message_type'],
                'ai_retrieval_chunks_candidates_index',
            );
            $table->index(['message_id', 'source']);
            $table->index(['sender_id', 'created_at']);
        });

        // How far each conversation has been indexed: the last `messages.sequence`
        // looked at (the (conversation_id, sequence) index walks it).
        Schema::create('ai_retrieval_cursors', function (Blueprint $table) {
            $table->foreignId('conversation_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('last_sequence')->default(0);
            $table->timestamps();
        });

        // Messages to look at again: a transcript arrived, a post was edited,
        // or a person's daily budget was spent when their message came up.
        Schema::create('ai_retrieval_dirty', function (Blueprint $table) {
            $table->foreignId('message_id')->primary()->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('not_before')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'not_before']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_retrieval_dirty');
        Schema::dropIfExists('ai_retrieval_cursors');
        Schema::dropIfExists('ai_retrieval_chunks');
    }
};
