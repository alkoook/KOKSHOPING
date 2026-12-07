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
        Schema::create('inventory_inspections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_return_item_id')->constrained()->restrictOnDelete();
            $table->string('outcome', 20);
            $table->decimal('quantity', 20, 4);
            $table->decimal('functional_cost', 20, 4);
            $table->string('reason', 1000);
            $table->uuid('request_key')->unique();
            $table->foreignId('stock_movement_id')->nullable()->unique()->constrained('stock_movements')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->date('inspected_on');
            $table->string('status', 20)->default('draft');
            $table->timestamps();
            $table->index(['sales_return_item_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_inspections');
    }
};
