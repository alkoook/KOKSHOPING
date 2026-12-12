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
        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('badge', 80)->nullable();
            $table->string('image_path')->nullable();
            $table->string('scope', 20);
            $table->foreignId('product_id')->nullable()->constrained('products')->restrictOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained('product_variants')->restrictOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('categories')->restrictOnDelete();
            $table->string('discount_type', 24);
            $table->decimal('value', 20, 4);
            $table->string('currency_code', 3)->nullable();
            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->unsignedSmallInteger('minimum_quantity')->default(1);
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('usage_count')->default(0);
            $table->unsignedInteger('priority')->default(0);
            $table->boolean('is_active')->default(false);
            $table->boolean('show_on_home')->default(false);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['is_active', 'starts_at', 'ends_at']);
            $table->index(['scope', 'priority']);
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->foreignId('promotion_id')->nullable()->constrained('promotions')->restrictOnDelete();
            $table->decimal('original_unit_price', 20, 4)->nullable();
            $table->decimal('effective_unit_price', 20, 4)->nullable();
        });

        Schema::table('sales_invoice_items', function (Blueprint $table): void {
            $table->foreignId('promotion_id')->nullable()->constrained('promotions')->restrictOnDelete();
            $table->decimal('original_unit_price', 20, 4)->nullable();
            $table->decimal('effective_unit_price', 20, 4)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sales_invoice_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('promotion_id');
            $table->dropColumn(['original_unit_price', 'effective_unit_price']);
        });
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('promotion_id');
            $table->dropColumn(['original_unit_price', 'effective_unit_price']);
        });
        Schema::dropIfExists('promotions');
    }
};
