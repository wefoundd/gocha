<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI business drafts (3-05, docs/design/business-extraction.md).
 *
 * business_drafts: one extraction run and its result. `result` holds the
 * validated draft (every field marked ai_draft with its source); nothing in
 * it is live until the owner approves it (BusinessDraftService::apply).
 * `partial` holds the validated website half while the upload half runs.
 *
 * business_draft_uploads: menu or price-list photos and PDFs the owner gave
 * for extraction, on the private disk.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_draft_uploads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_listing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            // Private disk, business-drafts/{listing}/{random}.{ext}; extension from the sniffed content.
            $table->string('path', 255);
            $table->string('mime', 64);
            $table->unsignedInteger('bytes');
            // 1 for an image, the counted pages for a PDF.
            $table->unsignedSmallInteger('pages')->default(1);
            $table->timestamps();

            $table->index(['business_listing_id', 'id']);
        });

        Schema::create('business_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_listing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('website_read_id')->nullable()->constrained('business_website_reads')->nullOnDelete();
            // Upload ids chosen at start (JSON list).
            $table->text('upload_ids')->nullable();
            // queued | running | done | failed
            $table->string('status', 16);
            // website | uploads: the part the next job runs. Internal.
            $table->string('stage', 16)->nullable();
            // A short code only. Never content.
            $table->string('reason', 40)->nullable();
            $table->longText('partial')->nullable();
            $table->longText('result')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->index(['business_listing_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_drafts');
        Schema::dropIfExists('business_draft_uploads');
    }
};
