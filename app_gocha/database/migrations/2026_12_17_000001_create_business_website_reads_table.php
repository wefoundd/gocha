<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Website reads (3-04, docs/design/website-reader.md). One row per read of a
 * business owner's website: status, a short reason code, and the extracted
 * text and image URLs for the AI extraction step (3-05). `result` is
 * untrusted content from the public web; it is data, never instructions.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('business_website_reads')) {
            return;
        }

        Schema::create('business_website_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_listing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            // text, not string: a URL may be up to 2048 characters.
            $table->text('url');
            $table->text('final_url')->nullable();
            // queued | running | done | failed
            $table->string('status', 16);
            // A short code only (address_blocked, robots_disallowed, timeout...). Never content.
            $table->string('reason', 40)->nullable();
            // rules | unavailable_allow_all | unreachable_disallow_all
            $table->string('robots_policy', 40)->nullable();
            $table->unsignedSmallInteger('pages_fetched')->default(0);
            // JSON. longText: several pages of text and JSON-LD can outgrow TEXT (64 KB).
            $table->longText('result')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['business_listing_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_website_reads');
    }
};
