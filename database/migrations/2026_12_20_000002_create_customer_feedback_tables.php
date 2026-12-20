<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Create the customer feedback tables and register the management permission.
     */
    public function up(): void
    {
        Schema::create('customer_feedback', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('type', 20);
            $table->text('message');
            $table->string('status', 20)->default('new');
            $table->boolean('is_approved')->default(false);
            $table->text('internal_notes')->nullable();
            $table->char('content_hash', 64);
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['is_approved', 'created_at']);
            $table->index('content_hash');
        });

        Schema::create('customer_feedback_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_feedback_id')->constrained('customer_feedback')->cascadeOnDelete();
            $table->string('path');
            $table->string('mime_type', 50);
            $table->unsignedInteger('size');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->timestamps();

            $table->index('customer_feedback_id');
        });

        if (Schema::hasTable('permissions') && Schema::hasTable('roles')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            Permission::findOrCreate('feedback.manage', 'web');
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            foreach (['Super Admin', 'Admin'] as $roleName) {
                Role::query()->where('name', $roleName)->where('guard_name', 'web')->first()
                    ?->givePermissionTo('feedback.manage');
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_feedback_images');
        Schema::dropIfExists('customer_feedback');
    }
};
