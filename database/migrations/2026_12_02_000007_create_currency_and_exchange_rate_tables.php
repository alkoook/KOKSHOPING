<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create currency, functional currency, and exchange rate tables.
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
            $table->unsignedTinyInteger('singleton_key')->default(1)->unique();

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

    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
        Schema::dropIfExists('accounting_configurations');
        Schema::dropIfExists('currencies');
    }
};
