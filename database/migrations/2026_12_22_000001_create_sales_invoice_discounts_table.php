<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_invoice_discounts', function (Blueprint $table) {
            $table->id();
            $table->string('discount_number')->unique();
            $table->foreignId('sales_invoice_id')->constrained()->restrictOnDelete();
            $table->string('discount_type', 20);
            $table->decimal('value', 20, 4);
            $table->decimal('amount', 20, 4);
            $table->string('status', 30)->default('draft');
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->char('request_payload_hash', 64)->nullable();
            $table->uuid('request_key')->unique();
            $table->text('reason')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->index(['sales_invoice_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_invoice_discounts');
    }
};
