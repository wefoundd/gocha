<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Device token rotation (docs/design/auth-tokens.md). The columns are
     * nullable and existing rows are left as they are: tokens without an
     * expiry keep working for shipped builds.
     */
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            // The token this one replaces. Unconfirmed while last_used_at is null.
            $table->unsignedBigInteger('rotated_from_id')->nullable()->index();
            // How the successor was issued: "rotate" or "switch".
            $table->string('rotated_via', 16)->nullable();
            // Set on the old token once its successor was used.
            $table->timestamp('rotated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropIndex(['rotated_from_id']);
            $table->dropColumn(['rotated_from_id', 'rotated_via', 'rotated_at']);
        });
    }
};
