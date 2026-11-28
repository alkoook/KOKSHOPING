<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $table) {
            $table->string('code', 3)->primary();
            $table->string('name');
            $table->unsignedTinyInteger('decimal_places')->default(2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        DB::table('currencies')->insert([
            ['code' => 'USD', 'name' => 'US Dollar', 'decimal_places' => 2, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['code' => 'SYP', 'name' => 'Syrian Pound', 'decimal_places' => 2, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        Schema::create('accounting_configurations', function (Blueprint $table) {
            $table->id();
            $table->string('functional_currency_code', 3);
            $table->timestamp('activated_at')->nullable();
            $table->foreignId('activated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->foreign('functional_currency_code')->references('code')->on('currencies')->restrictOnDelete();
        });

        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->string('base_currency_code', 3);
            $table->string('quote_currency_code', 3);
            $table->decimal('rate', 28, 12);
            $table->string('rate_type', 20);
            $table->date('effective_on');
            $table->string('source');
            $table->string('source_reference')->nullable();
            $table->boolean('is_override')->default(false);
            $table->foreignId('supersedes_exchange_rate_id')->nullable()->constrained('exchange_rates')->restrictOnDelete();
            $table->text('override_reason')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('authorized_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('authorized_at')->nullable();
            $table->timestamps();

            $table->foreign('base_currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->foreign('quote_currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->index(['base_currency_code', 'quote_currency_code', 'rate_type', 'effective_on'], 'exchange_rate_lookup_index');
        });

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->string('functional_currency_code', 3)->nullable()->after('entry_date');
            $table->foreign('functional_currency_code')->references('code')->on('currencies')->restrictOnDelete();
        });

        Schema::table('journal_entry_lines', function (Blueprint $table) {
            $table->string('transaction_currency_code', 3)->nullable()->after('account_id');
            $table->decimal('transaction_debit', 20, 4)->nullable()->after('credit');
            $table->decimal('transaction_credit', 20, 4)->nullable()->after('transaction_debit');
            $table->decimal('normalized_transaction_debit', 20, 4)->nullable()->after('transaction_credit');
            $table->decimal('normalized_transaction_credit', 20, 4)->nullable()->after('normalized_transaction_debit');
            $table->string('syp_denomination', 10)->nullable()->after('normalized_transaction_credit');
            $table->decimal('denomination_ratio', 20, 8)->nullable()->after('syp_denomination');
            $table->foreignId('exchange_rate_id')->nullable()->after('denomination_ratio')->constrained()->restrictOnDelete();
            $table->decimal('exchange_rate_snapshot', 28, 12)->nullable()->after('exchange_rate_id');
            $table->string('exchange_rate_base_currency_code', 3)->nullable()->after('exchange_rate_snapshot');
            $table->string('exchange_rate_quote_currency_code', 3)->nullable()->after('exchange_rate_base_currency_code');
            $table->string('exchange_rate_type', 20)->nullable()->after('exchange_rate_quote_currency_code');
            $table->date('exchange_rate_effective_on')->nullable()->after('exchange_rate_type');
            $table->string('exchange_rate_source')->nullable()->after('exchange_rate_effective_on');

            $table->foreign('transaction_currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->foreign('exchange_rate_base_currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->foreign('exchange_rate_quote_currency_code')->references('code')->on('currencies')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('journal_entry_lines', function (Blueprint $table) {
            $table->dropForeign(['transaction_currency_code']);
            $table->dropForeign(['exchange_rate_base_currency_code']);
            $table->dropForeign(['exchange_rate_quote_currency_code']);
            $table->dropConstrainedForeignId('exchange_rate_id');
            $table->dropColumn([
                'transaction_currency_code', 'transaction_debit', 'transaction_credit',
                'normalized_transaction_debit', 'normalized_transaction_credit', 'syp_denomination',
                'denomination_ratio', 'exchange_rate_snapshot', 'exchange_rate_base_currency_code',
                'exchange_rate_quote_currency_code', 'exchange_rate_type', 'exchange_rate_effective_on',
                'exchange_rate_source',
            ]);
        });

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropForeign(['functional_currency_code']);
            $table->dropColumn('functional_currency_code');
        });

        Schema::dropIfExists('exchange_rates');
        Schema::dropIfExists('accounting_configurations');
        Schema::dropIfExists('currencies');
    }
};
