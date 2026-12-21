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
        Schema::table('promotions', function (Blueprint $table): void {
            $table->json('quantity_tiers')->nullable();
            $table->string('overflow_strategy', 24)->nullable();
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('order_source', 24)->nullable()->index();
            $table->text('internal_notes')->nullable();
            $table->text('manual_discount_reason')->nullable();
            $table->foreignId('manual_discount_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('shipping_override_reason')->nullable();
        });
        Schema::table('order_items', function (Blueprint $table): void {
            $table->decimal('automatic_discount_total', 20, 4)->nullable();
            $table->decimal('manual_discount_total', 20, 4)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn(['automatic_discount_total', 'manual_discount_total']);
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex(['order_source']);
            $table->dropConstrainedForeignId('manual_discount_by');
            $table->dropColumn(['order_source', 'internal_notes', 'manual_discount_reason', 'shipping_override_reason']);
        });
        Schema::table('promotions', function (Blueprint $table): void {
            $table->dropColumn(['quantity_tiers', 'overflow_strategy']);
        });
    }
};
