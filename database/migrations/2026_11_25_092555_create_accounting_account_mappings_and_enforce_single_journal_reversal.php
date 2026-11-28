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
        $duplicateReversals = DB::table('journal_entries')
            ->whereNotNull('reversal_of_id')
            ->select('reversal_of_id')
            ->groupBy('reversal_of_id')
            ->havingRaw('COUNT(reversal_of_id) > 1')
            ->exists();

        if ($duplicateReversals) {
            throw new RuntimeException('Cannot enforce one reversal per journal entry: duplicate reversal_of_id values already exist. Review records before retrying this migration.');
        }

        Schema::create('accounting_account_mappings', function (Blueprint $table): void {
            $table->id();
            $table->string('purpose', 60)->unique();
            $table->foreignId('account_id')->unique()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('configured_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->unique('reversal_of_id', 'journal_entries_single_reversal_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->dropUnique('journal_entries_single_reversal_unique');
        });

        Schema::dropIfExists('accounting_account_mappings');
    }
};
