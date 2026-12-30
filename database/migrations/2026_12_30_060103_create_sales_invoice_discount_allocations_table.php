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
        Schema::create('sales_invoice_discount_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_invoice_discount_id');
            $table->foreignId('sales_invoice_item_id');
            $table->foreign('sales_invoice_discount_id', 'discount_alloc_discount_fk')->references('id')->on('sales_invoice_discounts');
            $table->foreign('sales_invoice_item_id', 'discount_alloc_item_fk')->references('id')->on('sales_invoice_items');
            $table->decimal('amount', 20, 4);
            $table->timestamps();
            $table->unique(['sales_invoice_discount_id', 'sales_invoice_item_id'], 'sales_discount_allocation_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sales_invoice_discount_allocations');
    }
};
