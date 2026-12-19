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
        Schema::create('couriers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone', 40);
            $table->string('whatsapp', 40)->nullable();
            $table->string('photo_path')->nullable();
            $table->string('kind', 20)->default('internal');
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('courier_shipping_areas', function (Blueprint $table) {
            $table->foreignId('courier_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shipping_area_id')->constrained()->cascadeOnDelete();
            $table->primary(['courier_id', 'shipping_area_id']);
        });

        Schema::create('courier_treasury_accounts', function (Blueprint $table) {
            $table->foreignId('courier_id')->constrained()->restrictOnDelete();
            $table->foreignId('treasury_account_id')->unique()->constrained()->restrictOnDelete();
            $table->string('currency_code', 3);
            $table->primary(['courier_id', 'currency_code']);
        });

        Schema::create('delivery_batches', function (Blueprint $table) {
            $table->id();
            $table->string('batch_number')->unique();
            $table->foreignId('courier_id')->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['courier_id', 'status']);
        });

        Schema::create('delivery_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('active_order_id')->nullable()->unique()->constrained('orders')->restrictOnDelete();
            $table->foreignId('delivery_batch_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('courier_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('status', 30)->default('prepared');
            $table->string('outcome', 30)->nullable();
            $table->timestamp('prepared_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('reported_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('rescheduled_for')->nullable();
            $table->timestamp('parcel_received_at')->nullable();
            $table->string('parcel_condition', 20)->nullable();
            $table->text('parcel_inspection_notes')->nullable();
            $table->timestamp('parcel_inspected_at')->nullable();
            $table->foreignId('parcel_inspected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('reported_amount', 20, 4)->nullable();
            $table->string('reported_currency', 3)->nullable();
            $table->string('reported_denomination', 10)->nullable();
            $table->text('outcome_notes')->nullable();
            $table->string('proof_path')->nullable();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['courier_id', 'status']);
            $table->index(['delivery_batch_id', 'status']);
            $table->index(['status', 'parcel_received_at']);
        });

        Schema::create('courier_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('courier_id')->constrained()->restrictOnDelete();
            $table->foreignId('delivery_batch_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_treasury_account_id')->constrained('treasury_accounts')->restrictOnDelete();
            $table->foreignId('destination_treasury_account_id')->constrained('treasury_accounts')->restrictOnDelete();
            $table->foreignId('treasury_movement_id')->unique()->constrained('treasury_movements')->restrictOnDelete();
            $table->string('currency_code', 3);
            $table->string('syp_denomination', 10)->nullable();
            $table->decimal('amount', 20, 4);
            $table->decimal('normalized_amount', 20, 4);
            $table->uuid('idempotency_key')->unique();
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->string('reference');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['delivery_batch_id', 'currency_code']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('courier_settlements');
        Schema::dropIfExists('delivery_assignments');
        Schema::dropIfExists('delivery_batches');
        Schema::dropIfExists('courier_treasury_accounts');
        Schema::dropIfExists('courier_shipping_areas');
        Schema::dropIfExists('couriers');
    }
};
