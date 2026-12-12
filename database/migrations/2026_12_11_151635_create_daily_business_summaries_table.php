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
        Schema::create('daily_business_summaries', function (Blueprint $table) {
            $table->id();
            $table->date('business_date');
            $table->unsignedInteger('revision');
            $table->string('status', 20)->default('queued');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->json('snapshot')->nullable();
            $table->longText('message')->nullable();
            $table->unsignedSmallInteger('delivered_parts')->default(0);
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('error_message')->nullable();
            $table->timestamps();

            $table->unique(['business_date', 'revision']);
            $table->index(['status', 'business_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('daily_business_summaries');
    }
};
