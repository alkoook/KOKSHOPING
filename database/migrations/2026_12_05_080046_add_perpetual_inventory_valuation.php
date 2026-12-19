<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('inventory_levels', function (Blueprint $table) {
            $table->decimal('valuation_quantity', 20, 4)->nullable();
            $table->decimal('valuation_value', 20, 4)->nullable();
            $table->string('valuation_currency_code', 3)->nullable();
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->decimal('functional_value_change', 20, 4)->nullable();
            $table->decimal('functional_value_before', 20, 4)->nullable();
            $table->decimal('functional_value_after', 20, 4)->nullable();
            $table->decimal('unit_cost_snapshot', 28, 12)->nullable();
            $table->string('valuation_currency_code', 3)->nullable();
        });

        Schema::create('inventory_openings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_level_id')->unique()->constrained('inventory_levels')->restrictOnDelete();
            $table->date('opening_date');
            $table->decimal('verified_quantity', 20, 4);
            $table->decimal('functional_value', 20, 4);
            $table->string('functional_currency_code', 3);
            $table->foreignId('counterpart_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->text('verification_note');
            $table->timestamps();
        });

        Schema::create('inventory_cost_layers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_variant_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->foreignId('inventory_opening_id')->nullable()->unique()->constrained('inventory_openings')->restrictOnDelete();
            $table->foreignId('purchase_invoice_item_id')->nullable()->constrained('purchase_invoice_items')->restrictOnDelete();
            $table->foreignId('parent_layer_id')->nullable()->constrained('inventory_cost_layers')->restrictOnDelete();
            $table->decimal('original_quantity', 20, 4);
            $table->decimal('remaining_quantity', 20, 4);
            $table->decimal('original_functional_value', 20, 4);
            $table->decimal('remaining_functional_value', 20, 4);
            $table->decimal('original_unit_cost', 20, 4)->nullable();
            $table->string('transaction_currency_code', 3);
            $table->string('functional_currency_code', 3);
            $table->string('syp_denomination', 16)->nullable();
            $table->foreignId('exchange_rate_id')->nullable()->constrained('exchange_rates')->restrictOnDelete();
            $table->decimal('exchange_rate_snapshot', 28, 12)->nullable();
            $table->timestamp('received_at');
            $table->timestamps();

            $table->index(['warehouse_id', 'product_variant_id', 'received_at', 'id'], 'inventory_layers_fifo_index');
            $table->index(['source_movement_id', 'parent_layer_id'], 'inventory_layers_source_index');
        });

        Schema::create('inventory_layer_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_movement_id')->constrained('stock_movements')->restrictOnDelete();
            $table->foreignId('inventory_cost_layer_id')->constrained('inventory_cost_layers')->restrictOnDelete();
            $table->decimal('quantity', 20, 4);
            $table->decimal('functional_value', 20, 4);
            $table->timestamps();

            $table->unique(['stock_movement_id', 'inventory_cost_layer_id'], 'inventory_allocation_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_layer_allocations');
        Schema::dropIfExists('inventory_cost_layers');
        Schema::dropIfExists('inventory_openings');
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropColumn(['functional_value_change', 'functional_value_before', 'functional_value_after', 'unit_cost_snapshot', 'valuation_currency_code']);
        });
        Schema::table('inventory_levels', function (Blueprint $table) {
            $table->dropColumn(['valuation_quantity', 'valuation_value', 'valuation_currency_code']);
        });
    }
};
