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
        Schema::create('courier_financial_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_batch_id')->constrained()->restrictOnDelete();
            $table->foreignId('courier_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20);
            $table->string('status', 20)->default('pending');
            $table->string('currency_code', 3);
            $table->string('syp_denomination', 10)->nullable();
            $table->decimal('amount', 20, 4);
            $table->decimal('normalized_amount', 20, 4);
            $table->uuid('request_key')->unique();
            $table->text('reason');
            $table->text('review_notes')->nullable();
            $table->foreignId('expense_category_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('expense_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('reported_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['delivery_batch_id', 'status', 'kind'], 'courier_adjustments_batch_status_kind');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('courier_financial_adjustments');
    }
};
