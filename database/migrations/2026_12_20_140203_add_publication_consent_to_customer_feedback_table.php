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
        if (! Schema::hasColumn('customer_feedback', 'publication_consent')) {
            Schema::table('customer_feedback', function (Blueprint $table) {
                $table->boolean('publication_consent')->default(false)->after('is_approved');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('customer_feedback', 'publication_consent')) {
            Schema::table('customer_feedback', function (Blueprint $table) {
                $table->dropColumn('publication_consent');
            });
        }
    }
};
