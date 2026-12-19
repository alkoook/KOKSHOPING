<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create accounts, periods, and journal tables.
     */
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->string('code', 40)->unique();
            $table->string('name');
            $table->string('type', 20);
            $table->string('normal_balance', 10);
            $table->boolean('is_active')->default(true);
            $table->boolean('allows_posting')->default(true);
            $table->boolean('is_control_account')->default(false);
            $table->text('description')->nullable();
            $table->timestamps();

            $table->index(['parent_id', 'is_active']);
            $table->index(['type', 'is_active']);
        });

        Schema::create('financial_periods', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('status', 20)->default('open');
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('revalued_at')->nullable();
            $table->foreignId('revalued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('revaluation_journal_entry_id')->nullable();
            $table->unsignedBigInteger('revaluation_rate_version_id')->nullable();
            $table->timestamps();

            $table->index(['starts_on', 'ends_on', 'status']);
        });

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->string('entry_number')->unique();
            $table->foreignId('financial_period_id')->constrained()->restrictOnDelete();
            $table->date('entry_date');
            $table->string('status', 20)->default('draft');
            $table->string('posting_type', 80);
            $table->string('source_type');
            $table->unsignedBigInteger('source_id');
            $table->uuid('idempotency_key')->unique();
            $table->foreignId('reversal_of_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->string('description');
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->unique(['source_type', 'source_id', 'posting_type'], 'journal_source_posting_unique');
            $table->index(['entry_date', 'status']);
            $table->index(['financial_period_id', 'entry_date']);
            $table->unique('reversal_of_id', 'journal_entries_single_reversal_unique');
            $table->string('functional_currency_code', 3)->nullable();
            $table->foreign('functional_currency_code')->references('code')->on('currencies')->restrictOnDelete();
        });

        Schema::create('journal_entry_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_entry_id')->constrained()->restrictOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->decimal('debit', 20, 4)->default(0);
            $table->decimal('credit', 20, 4)->default(0);
            $table->string('description')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'journal_entry_id']);
            $table->string('transaction_currency_code', 3)->nullable();
            $table->decimal('transaction_debit', 20, 4)->nullable();
            $table->decimal('transaction_credit', 20, 4)->nullable();
            $table->decimal('normalized_transaction_debit', 20, 4)->nullable();
            $table->decimal('normalized_transaction_credit', 20, 4)->nullable();
            $table->string('syp_denomination', 10)->nullable();
            $table->decimal('denomination_ratio', 20, 8)->nullable();
            $table->foreignId('exchange_rate_id')->nullable()->constrained('exchange_rates')->restrictOnDelete();
            $table->decimal('exchange_rate_snapshot', 28, 12)->nullable();
            $table->string('exchange_rate_base_currency_code', 3)->nullable();
            $table->string('exchange_rate_quote_currency_code', 3)->nullable();
            $table->string('exchange_rate_type', 20)->nullable();
            $table->date('exchange_rate_effective_on')->nullable();
            $table->string('exchange_rate_source')->nullable();

            $table->foreign('transaction_currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->foreign('exchange_rate_base_currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->foreign('exchange_rate_quote_currency_code')->references('code')->on('currencies')->restrictOnDelete();
        });

        Schema::table('financial_periods', function (Blueprint $table): void {
            $table->foreign('revaluation_journal_entry_id')->references('id')->on('journal_entries')->restrictOnDelete();
        });

        Schema::create('accounting_account_mappings', function (Blueprint $table): void {
            $table->id();
            $table->string('purpose', 60)->unique();
            $table->foreignId('account_id')->unique()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('configured_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounting_account_mappings');
        Schema::table('financial_periods', function (Blueprint $table): void {
            $table->dropForeign(['revaluation_journal_entry_id']);
        });
        Schema::dropIfExists('journal_entry_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('financial_periods');
        Schema::dropIfExists('accounts');
    }
};
