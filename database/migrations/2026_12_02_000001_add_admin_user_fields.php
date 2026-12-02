<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add application-specific account fields.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 40)->nullable()->after('email');
            $table->boolean('is_active')->default(true)->index()->after('password');
            $table->string('locale', 5)->default('ar')->after('is_active');
            $table->string('theme', 20)->default('system')->after('locale');
            $table->timestamp('last_login_at')->nullable()->after('theme');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['phone', 'is_active', 'locale', 'theme', 'last_login_at']);
        });
    }
};
