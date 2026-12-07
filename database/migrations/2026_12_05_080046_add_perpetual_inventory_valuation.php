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
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_openings');
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropColumn(['functional_value_change', 'functional_value_before', 'functional_value_after', 'unit_cost_snapshot', 'valuation_currency_code']);
        });
        Schema::table('inventory_levels', function (Blueprint $table) {
            $table->dropColumn(['valuation_quantity', 'valuation_value', 'valuation_currency_code']);
        });
    }
};
