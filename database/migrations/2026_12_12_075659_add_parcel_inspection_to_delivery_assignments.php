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
        Schema::table('delivery_assignments', function (Blueprint $table) {
            $table->timestamp('parcel_received_at')->nullable();
            $table->string('parcel_condition', 20)->nullable();
            $table->text('parcel_inspection_notes')->nullable();
            $table->timestamp('parcel_inspected_at')->nullable();
            $table->foreignId('parcel_inspected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->index(['status', 'parcel_received_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('delivery_assignments', function (Blueprint $table) {
            $table->dropIndex(['status', 'parcel_received_at']);
            $table->dropConstrainedForeignId('parcel_inspected_by');
            $table->dropColumn(['parcel_received_at', 'parcel_condition', 'parcel_inspection_notes', 'parcel_inspected_at']);
        });
    }
};
