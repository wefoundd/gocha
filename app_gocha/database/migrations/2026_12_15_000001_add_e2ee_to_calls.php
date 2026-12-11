<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * End-to-end media encryption for calls (1B-07, docs/design/calls-backend.md section 12).
 *
 * `e2ee` is fixed when the call is created. `e2ee_key` holds the call's media
 * key, encrypted with the app key (Laravel `encrypted` cast), only while the
 * call is live: it is set to NULL when the call ends.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            if (! Schema::hasColumn('calls', 'e2ee')) {
                $table->boolean('e2ee')->default(false);
            }
            if (! Schema::hasColumn('calls', 'e2ee_key')) {
                $table->text('e2ee_key')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->dropColumn(['e2ee', 'e2ee_key']);
        });
    }
};
