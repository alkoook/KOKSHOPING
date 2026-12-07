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
        Schema::create('shipping_methods', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedInteger('free_quantity_threshold')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('shipping_areas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipping_method_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->decimal('price', 20, 4);
            $table->string('currency_code', 3);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['shipping_method_id', 'name']);
        });
        Schema::create('product_free_shipping_methods', function (Blueprint $table) {
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shipping_method_id')->constrained()->cascadeOnDelete();
            $table->primary(['product_id', 'shipping_method_id'], 'product_shipping_method_primary');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('shipping_method_id')->nullable()->after('source_warehouse_id')->constrained()->nullOnDelete();
            $table->foreignId('shipping_area_id')->nullable()->after('shipping_method_id')->constrained()->nullOnDelete();
            $table->string('shipping_method_name')->nullable()->after('shipping_area_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shipping_area_id');
            $table->dropConstrainedForeignId('shipping_method_id');
            $table->dropColumn('shipping_method_name');
        });
        Schema::dropIfExists('product_free_shipping_methods');
        Schema::dropIfExists('shipping_areas');
        Schema::dropIfExists('shipping_methods');
    }
};
