<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public contact details and opening hours of a business (3-05). Written by
 * the owner: through the listing edit, or by approving an AI draft.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_listings', function (Blueprint $table) {
            $table->string('phone', 32)->nullable()->after('address');
            $table->string('email', 254)->nullable()->after('phone');
            // JSON list of {day, opens, closes}; see App\Support\OpeningHours.
            $table->text('opening_hours')->nullable()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('business_listings', function (Blueprint $table) {
            $table->dropColumn(['phone', 'email', 'opening_hours']);
        });
    }
};
