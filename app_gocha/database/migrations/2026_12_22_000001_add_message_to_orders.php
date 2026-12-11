<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Order and reservation cards (3-11, docs/design/orders.md section 10). The
 * card an order or reservation put in its business chat: one message, written
 * once under the order lock (CommerceCards), so a replayed create never posts
 * a second card. NULL for orders placed outside a chat, for a reservation's
 * payment order (its card is the reservation's) and for rows from before 3-11.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['orders', 'reservations'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->foreignId('message_id')
                    ->nullable()
                    ->after('conversation_id')
                    ->constrained('messages')
                    ->nullOnDelete();
                $blueprint->unique('message_id', $table.'_message_unique');
            });
        }
    }

    public function down(): void
    {
        foreach (['orders', 'reservations'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->dropUnique($table.'_message_unique');
                $blueprint->dropConstrainedForeignId('message_id');
            });
        }
    }
};
