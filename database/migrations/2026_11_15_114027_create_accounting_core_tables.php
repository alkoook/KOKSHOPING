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
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('journal_entry_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('financial_periods');
        Schema::dropIfExists('accounts');
    }
};
