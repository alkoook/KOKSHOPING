<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            // Null preserves the legacy fulfillment behavior for historical products.
            $table->string('fulfillment_mode', 32)->nullable()->after('track_inventory');
        });

        Schema::create('supplier_availabilities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_variant_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('unverified');
            $table->decimal('confirmed_quantity', 18, 4)->default(0);
            $table->decimal('reserved_quantity', 18, 4)->default(0);
            $table->decimal('estimated_unit_cost', 20, 4)->nullable();
            $table->string('estimated_currency', 3)->nullable();
            $table->foreign('estimated_currency')->references('code')->on('currencies')->restrictOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('supplier_reference')->nullable();
            $table->text('verification_note')->nullable();
            $table->timestamps();
            $table->index(['status', 'expires_at']);
        });

        Schema::create('supplier_quantity_reservations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_item_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_availability_id')->constrained('supplier_availabilities')->restrictOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->decimal('consumed_quantity', 18, 4)->default(0);
            $table->string('status', 20)->default('reserved');
            $table->timestamp('released_at')->nullable();
            $table->timestamp('fulfilled_at')->nullable();
            $table->timestamps();
            $table->index(['product_variant_id', 'status']);
        });

        Schema::create('supplier_procurements', function (Blueprint $table): void {
            $table->id();
            $table->uuid('idempotency_key')->unique();
            $table->foreignId('order_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_variant_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->decimal('original_unit_cost', 20, 4);
            $table->string('original_currency', 3);
            $table->foreign('original_currency')->references('code')->on('currencies')->restrictOnDelete();
            $table->string('syp_denomination', 10)->nullable();
            $table->decimal('functional_unit_cost', 20, 4)->nullable();
            $table->string('functional_currency', 3)->nullable();
            $table->foreign('functional_currency')->references('code')->on('currencies')->restrictOnDelete();
            $table->foreignId('exchange_rate_id')->nullable()->constrained('exchange_rates')->nullOnDelete();
            $table->decimal('exchange_rate_snapshot', 24, 12)->nullable();
            $table->timestamp('purchased_at');
            $table->string('supplier_receipt_reference')->nullable();
            $table->string('private_receipt_path')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['order_item_id', 'purchased_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_procurements');
        Schema::dropIfExists('supplier_quantity_reservations');
        Schema::dropIfExists('supplier_availabilities');
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('fulfillment_mode');
        });
    }
};
