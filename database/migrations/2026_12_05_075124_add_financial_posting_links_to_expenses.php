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
        Schema::table('expense_categories', function (Blueprint $table) {
            $table->foreignId('ledger_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->string('syp_denomination', 10)->nullable();
            $table->foreignId('treasury_movement_id')->nullable()->unique()->constrained('treasury_movements')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('posted_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropColumn('syp_denomination');
            $table->dropConstrainedForeignId('treasury_movement_id');
            $table->dropConstrainedForeignId('journal_entry_id');
            $table->dropConstrainedForeignId('posted_by');
            $table->dropColumn('posted_at');
        });

        Schema::table('expense_categories', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ledger_account_id');
        });
    }
};
