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
        Schema::table('customers', function (Blueprint $table) {
            $table->string('phone_normalized', 24)->nullable()->unique()->after('phone');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('source_warehouse_id')->nullable()->after('customer_id')->constrained('warehouses')->restrictOnDelete();
            $table->uuid('tracking_token')->nullable()->unique()->after('order_number');
            $table->string('customer_alternative_phone', 40)->nullable()->after('customer_phone');
            $table->string('shipping_region')->nullable()->after('shipping_address');
            $table->string('shipping_city')->nullable()->after('shipping_region');
            $table->string('shipping_area')->nullable()->after('shipping_city');
            $table->string('shipping_landmark')->nullable()->after('shipping_area');
            $table->string('payment_method', 30)->nullable()->after('payment_status');
            $table->index(['customer_phone', 'created_at']);
        });

        Schema::create('payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('method', 30);
            $table->string('status', 30)->default('pending_verification');
            $table->string('currency', 3);
            $table->decimal('amount', 20, 4);
            $table->string('reference', 120)->nullable();
            $table->uuid('idempotency_key')->unique();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['order_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_attempts');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['customer_phone', 'created_at']);
            $table->dropConstrainedForeignId('source_warehouse_id');
            $table->dropColumn([
                'tracking_token',
                'customer_alternative_phone',
                'shipping_region',
                'shipping_city',
                'shipping_area',
                'shipping_landmark',
                'payment_method',
            ]);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['phone_normalized']);
            $table->dropColumn('phone_normalized');
        });
    }
};
