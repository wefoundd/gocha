<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Orders and reservations (3-10, docs/design/orders.md). Money columns hold
 * integer minor units. Business, customer and item links are nullable and set
 * to NULL on delete: an order is a record of a sale and outlives all three.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            // `order`, or `reservation` for the payment of a paid reservation.
            $table->string('kind', 16)->default('order');
            $table->foreignId('business_listing_id')->nullable()->constrained('business_listings')->nullOnDelete();
            $table->string('business_name');
            $table->foreignId('customer_user_id')->nullable()->constrained('users')->nullOnDelete();
            // The chat the order card lives in (3-11).
            $table->foreignId('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->string('status', 24);
            $table->string('fulfilment_type', 16)->nullable();
            $table->text('delivery_address')->nullable();
            $table->text('pickup_note')->nullable();
            $table->text('customer_note')->nullable();
            $table->char('currency', 3);
            $table->unsignedBigInteger('total_minor');
            // Gocha's fee. NULL until 3-14 snapshots it; nothing in 3-10 writes these.
            $table->unsignedSmallInteger('fee_bps')->nullable();
            $table->unsignedBigInteger('fee_minor')->nullable();
            // One PaymentIntent per order (3-14).
            $table->string('payment_intent_id')->nullable()->unique();
            // Client-supplied, per customer. NULL for the order of a paid reservation.
            // Compared byte for byte: `Key-1` and `key-1` are two keys.
            $this->binary($table->string('idempotency_key', 64)->nullable());
            $table->char('request_hash', 64)->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('refund_requested_at')->nullable();
            $table->dateTime('refunded_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            // Set once, under the order lock, when stock went back to the catalog.
            $table->dateTime('stock_released_at')->nullable();
            $table->timestamps();

            $table->unique(['customer_user_id', 'idempotency_key']);
            $table->index(['business_listing_id', 'status']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('catalog_item_id')->nullable()->constrained('catalog_items')->nullOnDelete();
            // Everything below is a copy made when the order was placed.
            $table->string('item_type', 16);
            $table->string('name', 120);
            $table->unsignedBigInteger('unit_price_minor');
            $table->json('options');
            $table->unsignedBigInteger('options_total_minor')->default(0);
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('line_total_minor');
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            // True when this line took units out of a tracked stock.
            $table->boolean('stock_decremented')->default(false);
            $table->timestamps();
        });

        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_listing_id')->nullable()->constrained('business_listings')->nullOnDelete();
            $table->string('business_name');
            $table->foreignId('customer_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->foreignId('catalog_item_id')->nullable()->constrained('catalog_items')->nullOnDelete();
            $table->string('service_name', 120);
            $table->unsignedSmallInteger('duration_minutes');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->unsignedSmallInteger('party_size')->default(1);
            $table->text('customer_note')->nullable();
            $table->string('status', 24);
            $table->string('payment_mode', 16)->default('none');
            $table->unsignedBigInteger('price_minor')->default(0);
            $table->char('currency', 3);
            // The order that carries the payment, when payment_mode is not `none`.
            $table->foreignId('order_id')->nullable()->unique()->constrained('orders')->nullOnDelete();
            $this->binary($table->string('idempotency_key', 64));
            $table->char('request_hash', 64);
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['customer_user_id', 'idempotency_key']);
            $table->index(['catalog_item_id', 'status', 'starts_at']);
            $table->index(['business_listing_id', 'status']);
        });

        // Audit trail: every status change of an order or reservation.
        Schema::create('commerce_transitions', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 16);
            $table->unsignedBigInteger('subject_id');
            $table->string('actor', 16);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->string('reason', 48);
            $table->text('note')->nullable();
            $table->dateTime('created_at');

            $table->index(['subject_type', 'subject_id', 'id']);
        });
    }

    /**
     * MySQL / MariaDB compare strings case-insensitively by default, so two
     * idempotency keys differing only in case would hit the unique index or
     * replay each other's order. Keys are ASCII (IdempotencyKey allows
     * [A-Za-z0-9._:-]), so ascii_bin. SQLite already compares bytes.
     */
    private function binary(ColumnDefinition $column): void
    {
        if (in_array(DB::connection($this->getConnection())->getDriverName(), ['mysql', 'mariadb'], true)) {
            $column->charset('ascii')->collation('ascii_bin');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('commerce_transitions');
        Schema::dropIfExists('reservations');
        Schema::dropIfExists('order_lines');
        Schema::dropIfExists('orders');
    }
};
