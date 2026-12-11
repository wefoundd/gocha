<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business catalog (3-09, docs/design/catalog.md). Money columns hold integer
 * minor units; there is no float or decimal money column anywhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_listing_id')->constrained('business_listings')->cascadeOnDelete();
            $table->string('type', 16)->default('product');
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->unsignedBigInteger('price_minor');
            $table->char('currency', 3);
            $table->string('photo_path')->nullable();
            $table->boolean('is_available')->default(true);
            // NULL = unlimited. 3-10 decrements it under a row lock.
            $table->unsignedInteger('stock')->nullable();
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['business_listing_id', 'deleted_at', 'sort_order']);
        });

        Schema::create('catalog_option_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalog_item_id')->constrained('catalog_items')->cascadeOnDelete();
            $table->string('name', 60);
            $table->boolean('is_required')->default(false);
            $table->string('selection', 8)->default('single');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['catalog_item_id', 'sort_order']);
        });

        Schema::create('catalog_option_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalog_option_group_id')->constrained('catalog_option_groups')->cascadeOnDelete();
            $table->string('name', 60);
            $table->unsignedBigInteger('price_delta_minor')->default(0);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['catalog_option_group_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_option_values');
        Schema::dropIfExists('catalog_option_groups');
        Schema::dropIfExists('catalog_items');
    }
};
