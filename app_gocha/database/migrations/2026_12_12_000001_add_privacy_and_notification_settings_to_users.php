<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Account settings that used to live only in the Settings screen (1A-11).
 *
 * - read_receipts_enabled: privacy, enforced by the server (markRead, message
 *   status, realtime `receipt` events).
 * - notify_*: notification preferences. Nothing sends pushes yet; push (1A-08)
 *   reads them with User::notificationPreferences().
 *
 * Every column defaults to on, which is how the app behaved before.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'read_receipts_enabled',
        'notify_messages',
        'notify_previews',
        'notify_sound',
    ];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (self::COLUMNS as $column) {
                if (! Schema::hasColumn('users', $column)) {
                    $table->boolean($column)->default(true);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
