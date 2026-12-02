<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create treasury, settlement, open-item, and allocation tables.
     */
    public function up(): void
    {
        Schema::create('accounting_control_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('purpose', 40)->unique();
            $table->foreignId('account_id')->unique()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('configured_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('treasury_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('type', 20);
            $table->string('fund_ownership', 20)->default('platform');
            $table->string('currency_code', 3);
            $table->foreignId('ledger_account_id')->unique()->constrained('accounts')->restrictOnDelete();
            $table->decimal('balance', 20, 4)->default(0);
            $table->decimal('functional_balance', 20, 4)->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->index(['currency_code', 'is_active']);
            $table->index(['fund_ownership', 'is_active']);
        });

        Schema::create('open_items', function (Blueprint $table) {
            $table->id();
            $table->string('item_number')->unique();
            $table->string('type', 20);
            $table->morphs('party');
            $table->nullableMorphs('source');
            $table->string('currency_code', 3);
            $table->decimal('original_amount', 20, 4);
            $table->decimal('normalized_amount', 20, 4);
            $table->decimal('functional_amount', 20, 4);
            $table->decimal('outstanding_amount', 20, 4);
            $table->decimal('outstanding_functional_amount', 20, 4);
            $table->string('syp_denomination', 10)->nullable();
            $table->foreignId('exchange_rate_id')->nullable()->constrained()->restrictOnDelete();
            $table->decimal('exchange_rate_snapshot', 28, 12)->nullable();
            $table->foreignId('recognition_journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->date('recognized_on');
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->date('due_date')->nullable();

            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->index(['type', 'status', 'recognized_on']);
            $table->index(['party_type', 'party_id', 'status'], 'open_item_party_status_index');
        });

        Schema::create('settlement_payments', function (Blueprint $table) {
            $table->id();
            $table->string('payment_number')->unique();
            $table->string('direction', 20);
            $table->morphs('party');
            $table->foreignId('treasury_account_id')->constrained()->restrictOnDelete();
            $table->string('fund_ownership', 20);
            $table->string('currency_code', 3);
            $table->decimal('original_amount', 20, 4);
            $table->decimal('normalized_amount', 20, 4);
            $table->decimal('functional_amount', 20, 4);
            $table->decimal('unapplied_amount', 20, 4);
            $table->decimal('unapplied_functional_amount', 20, 4);
            $table->string('syp_denomination', 10)->nullable();
            $table->foreignId('exchange_rate_id')->nullable()->constrained()->restrictOnDelete();
            $table->decimal('exchange_rate_snapshot', 28, 12)->nullable();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->date('paid_on');
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->text('description')->nullable();
            $table->timestamps();

            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->index(['party_type', 'party_id', 'status'], 'settlement_payment_party_status_index');
            $table->index(['paid_on', 'direction']);
        });

        Schema::create('treasury_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('treasury_account_id')->constrained()->restrictOnDelete();
            $table->string('type', 30);
            $table->string('direction', 3);
            $table->decimal('original_amount', 20, 4);
            $table->decimal('normalized_amount', 20, 4);
            $table->decimal('functional_amount', 20, 4);
            $table->decimal('balance_after', 20, 4);
            $table->decimal('functional_balance_after', 20, 4);
            $table->string('syp_denomination', 10)->nullable();
            $table->foreignId('exchange_rate_id')->nullable()->constrained()->restrictOnDelete();
            $table->decimal('exchange_rate_snapshot', 28, 12)->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->nullableMorphs('source');
            $table->uuid('transfer_group')->nullable()->index();
            $table->uuid('idempotency_key')->unique();
            $table->date('occurred_on');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->text('description')->nullable();
            $table->string('status', 20)->default('draft');
            $table->timestamps();

            $table->index(['treasury_account_id', 'occurred_on']);
        });

        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('settlement_payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('open_item_id')->constrained()->restrictOnDelete();
            $table->decimal('payment_amount', 20, 4);
            $table->decimal('document_amount', 20, 4);
            $table->decimal('payment_functional_amount', 20, 4);
            $table->decimal('document_functional_amount', 20, 4);
            $table->decimal('realized_fx_gain', 20, 4)->default(0);
            $table->decimal('realized_fx_loss', 20, 4)->default(0);
            $table->foreignId('settlement_exchange_rate_id')->nullable()->constrained('exchange_rates')->restrictOnDelete();
            $table->decimal('settlement_exchange_rate_snapshot', 28, 12)->nullable();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->date('allocated_on');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->timestamps();

            $table->index(['settlement_payment_id', 'allocated_on'], 'payment_allocation_payment_index');
            $table->index(['open_item_id', 'allocated_on'], 'payment_allocation_item_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('treasury_movements');
        Schema::dropIfExists('settlement_payments');
        Schema::dropIfExists('open_items');
        Schema::dropIfExists('treasury_accounts');
        Schema::dropIfExists('accounting_control_accounts');
    }
};
