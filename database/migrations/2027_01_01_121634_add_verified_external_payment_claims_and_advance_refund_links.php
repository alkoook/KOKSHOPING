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
        Schema::create('verified_external_payment_references', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 30);
            $table->string('account_scope', 64);
            $table->string('normalized_reference', 120)->collation('utf8mb4_bin');
            $table->foreignId('payment_attempt_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('treasury_account_id')->constrained()->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['provider', 'account_scope', 'normalized_reference'], 'verified_external_payment_identity');
        });
        Schema::table('payments', function (Blueprint $table): void {
            $table->foreignId('refunded_settlement_payment_id')->nullable()->unique()->constrained('settlement_payments')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new RuntimeException('Financial reference protection must not be removed automatically. Use a reviewed forward migration.');
    }
};
