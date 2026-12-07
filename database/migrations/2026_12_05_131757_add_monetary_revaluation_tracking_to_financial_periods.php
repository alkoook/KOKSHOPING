<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_periods', function (Blueprint $table) {
            $table->timestamp('revalued_at')->nullable();
            $table->foreignId('revalued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revaluation_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->unsignedBigInteger('revaluation_rate_version_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('financial_periods', function (Blueprint $table) {
            $table->dropConstrainedForeignId('revaluation_journal_entry_id');
            $table->dropConstrainedForeignId('revalued_by');
            $table->dropColumn('revalued_at');
            $table->dropColumn('revaluation_rate_version_id');
        });
    }
};
