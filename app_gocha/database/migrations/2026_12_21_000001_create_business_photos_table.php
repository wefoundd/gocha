<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business photos (3-07, docs/design/business-photos.md). A listing's gallery:
 * re-encoded JPEG files on the public disk, in the owner's order, one of them
 * optionally the cover. Each row records who ticked the rights statement and
 * when; the service refuses to create a row without it.
 *
 * Rows imported from the owner's website start `pending` (no file yet) and
 * become `ready` or `failed` in a queued job on the `website-reader` queue.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('business_photos')) {
            return;
        }

        Schema::create('business_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_listing_id')->constrained()->cascadeOnDelete();
            // pending | importing | ready | failed
            $table->string('status', 16);
            // A short code only (address_blocked, not_image, too_large...). Never content.
            $table->string('reason', 40)->nullable();
            // upload | website
            $table->string('source', 16);
            // The website image the owner picked; text, a URL may be 2048 characters. Untrusted.
            $table->text('source_url')->nullable();
            // Relative path on the public disk; null until the file exists.
            $table->string('path')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('bytes')->nullable();
            $table->boolean('is_cover')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            // The rights statement: who ticked it, when, and which wording.
            $table->foreignId('rights_confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rights_confirmed_at');
            $table->string('rights_statement', 40);
            $table->timestamps();

            $table->index(['business_listing_id', 'status', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_photos');
    }
};
