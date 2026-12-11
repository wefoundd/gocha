<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A web admin sign-in created on the Admins page (3-17) must choose its own
 * password at its first sign-in: the admin who created it knows the first one.
 * Existing sign-ins are not affected (default false).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_accounts', function (Blueprint $table) {
            $table->boolean('password_change_required')->default(false)->after('password_changed_at');
        });
    }

    public function down(): void
    {
        Schema::table('admin_accounts', function (Blueprint $table) {
            $table->dropColumn('password_change_required');
        });
    }
};
