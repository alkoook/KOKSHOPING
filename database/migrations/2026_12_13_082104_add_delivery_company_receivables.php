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
        Schema::create('delivery_companies', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('shipping_methods', function (Blueprint $table): void {
            $table->foreignId('delivery_company_id')->nullable()->constrained()->restrictOnDelete();
        });

        Schema::create('delivery_company_collections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_company_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('sales_invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_open_item_id')->constrained('open_items')->restrictOnDelete();
            $table->foreignId('company_open_item_id')->nullable()->unique()->constrained('open_items')->restrictOnDelete();
            $table->foreignId('payment_id')->nullable()->unique()->constrained('payments')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->string('currency_code', 3);
            $table->string('syp_denomination', 10)->nullable();
            $table->decimal('original_amount', 20, 4);
            $table->decimal('normalized_amount', 20, 4);
            $table->decimal('functional_amount', 20, 4)->default(0);
            $table->uuid('idempotency_key')->unique();
            $table->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['delivery_company_id', 'currency_code'], 'dc_collections_company_currency_idx');
        });

        Schema::create('delivery_company_settlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_company_id')->constrained()->restrictOnDelete();
            $table->foreignId('treasury_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('treasury_movement_id')->nullable()->unique()->constrained('treasury_movements')->restrictOnDelete();
            $table->foreignId('fx_journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->string('currency_code', 3);
            $table->string('syp_denomination', 10)->nullable();
            $table->decimal('original_amount', 20, 4);
            $table->decimal('normalized_amount', 20, 4);
            $table->decimal('functional_amount', 20, 4)->default(0);
            $table->decimal('historical_functional_amount', 20, 4)->default(0);
            $table->decimal('fee_original_amount', 20, 4)->default(0);
            $table->decimal('fee_normalized_amount', 20, 4)->default(0);
            $table->decimal('fee_functional_amount', 20, 4)->default(0);
            $table->foreignId('fee_expense_id')->nullable()->unique()->constrained('expenses')->restrictOnDelete();
            $table->string('reference', 255);
            $table->uuid('idempotency_key')->unique();
            $table->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['delivery_company_id', 'currency_code'], 'dc_settlements_company_currency_idx');
        });

        Schema::create('delivery_company_settlement_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_company_settlement_id');
            $table->foreign('delivery_company_settlement_id', 'dc_allocations_settlement_fk')->references('id')->on('delivery_company_settlements')->restrictOnDelete();
            $table->foreignId('delivery_company_collection_id');
            $table->foreign('delivery_company_collection_id', 'dc_allocations_collection_fk')->references('id')->on('delivery_company_collections')->restrictOnDelete();
            $table->decimal('normalized_amount', 20, 4);
            $table->decimal('functional_amount', 20, 4);
            $table->timestamps();
            $table->unique(['delivery_company_settlement_id', 'delivery_company_collection_id'], 'company_settlement_collection_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('delivery_company_settlement_allocations');
        Schema::dropIfExists('delivery_company_settlements');
        Schema::dropIfExists('delivery_company_collections');
        Schema::table('shipping_methods', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('delivery_company_id');
        });
        Schema::dropIfExists('delivery_companies');
    }
};
