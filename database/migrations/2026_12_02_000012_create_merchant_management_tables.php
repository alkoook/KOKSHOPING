<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create merchant management tables.
     */
    public function up(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('business_name');
            $table->string('slug')->unique();
            $table->string('business_category');
            $table->text('description')->nullable();
            $table->string('logo_path')->nullable();
            $table->string('cover_path')->nullable();
            $table->string('governorate', 120);
            $table->string('city_area', 180);
            $table->text('address')->nullable();
            $table->string('phone', 40);
            $table->string('whatsapp', 40)->nullable();
            $table->text('business_hours')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamp('suspended_at')->nullable();
            $table->foreignId('suspended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('suspension_reason')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'business_name']);
            $table->index(['business_category', 'status']);
        });

        Schema::create('merchant_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('price', 20, 4);
            $table->string('currency_code', 3);
            $table->string('syp_denomination', 10)->nullable();
            $table->unsignedInteger('duration_days');
            $table->unsignedInteger('max_published_listings');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('has_promotional_visibility')->default(false);
            $table->json('promotional_entitlements')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->index(['status', 'sort_order']);
        });

        Schema::create('merchant_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->restrictOnDelete();
            $table->foreignId('merchant_plan_id')->constrained()->restrictOnDelete();
            $table->foreignId('previous_subscription_id')->nullable()->constrained('merchant_subscriptions')->nullOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->date('grace_ends_on')->nullable();
            $table->string('status', 20);
            $table->string('plan_name_snapshot');
            $table->decimal('price_snapshot', 20, 4);
            $table->string('currency_code_snapshot', 3);
            $table->string('syp_denomination_snapshot', 10)->nullable();
            $table->unsignedInteger('duration_days_snapshot');
            $table->unsignedInteger('listing_capacity_snapshot');
            $table->boolean('promotional_visibility_snapshot')->default(false);
            $table->json('promotional_entitlements_snapshot')->nullable();
            $table->string('activation_basis', 30)->nullable();
            $table->text('activation_note')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('suspended_at')->nullable();
            $table->foreignId('suspended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('suspension_reason')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancellation_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign('currency_code_snapshot')->references('code')->on('currencies')->restrictOnDelete();
            $table->index(['merchant_id', 'status', 'starts_on', 'ends_on'], 'merchant_subscriptions_eligibility_index');
            $table->index(['status', 'ends_on']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('merchant_subscriptions');
        Schema::dropIfExists('merchant_plans');
        Schema::dropIfExists('merchants');
    }
};
