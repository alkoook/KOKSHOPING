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
        Schema::table('sales_returns', function (Blueprint $table): void {
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->decimal('refund_liability', 20, 4)->default(0);
            $table->char('request_payload_hash', 64)->nullable();
        });
        Schema::table('sales_return_items', function (Blueprint $table): void {
            $table->string('disposition', 20)->default('sellable');
            $table->decimal('functional_cost', 20, 4)->nullable();
            $table->decimal('tax_total', 20, 4)->default(0);
        });
        Schema::table('purchase_returns', function (Blueprint $table): void {
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->decimal('reimbursement_due', 20, 4)->default(0);
            $table->decimal('reimbursed_total', 20, 4)->default(0);
            $table->char('request_payload_hash', 64)->nullable();
        });
        Schema::table('purchase_return_items', function (Blueprint $table): void {
            $table->decimal('functional_cost', 20, 4)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('purchase_return_items', function (Blueprint $table): void {
            $table->dropColumn('functional_cost');
        });
        Schema::table('purchase_returns', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('journal_entry_id');
            $table->dropColumn(['reimbursement_due', 'reimbursed_total', 'request_payload_hash']);
        });
        Schema::table('sales_return_items', function (Blueprint $table): void {
            $table->dropColumn(['disposition', 'functional_cost', 'tax_total']);
        });
        Schema::table('sales_returns', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('journal_entry_id');
            $table->dropColumn(['refund_liability', 'request_payload_hash']);
        });
    }
};
