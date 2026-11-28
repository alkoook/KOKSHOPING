<?php

use App\Enums\MerchantPlanStatus;
use App\Livewire\Admin\MerchantPlans\Index as MerchantPlansIndex;
use App\Livewire\Admin\Merchants\Index as MerchantsIndex;
use App\Models\Merchant;
use App\Models\MerchantPlan;
use App\Models\MerchantSubscription;
use App\Models\User;
use App\Services\MerchantPlanService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

function merchantManagementAdmin(): User
{
    $admin = User::factory()->create();
    foreach (['merchants.view', 'merchants.manage', 'merchant_plans.manage', 'merchant_subscriptions.manage'] as $ability) {
        Gate::define($ability, fn (User $user): bool => $user->is($admin));
    }

    return $admin;
}

test('authorized administrators create merchants with validated images and an audit record', function () {
    Storage::fake('public');
    $admin = merchantManagementAdmin();

    Livewire::actingAs($admin)->test(MerchantsIndex::class)
        ->set('businessName', 'متجر الياسمين')
        ->set('slug', 'yasmeen-store')
        ->set('businessCategory', 'أزياء')
        ->set('governorate', 'دمشق')
        ->set('cityArea', 'المزة')
        ->set('phone', '+963 999 123 456')
        ->set('logo', UploadedFile::fake()->image('logo.png', 400, 400))
        ->call('save')
        ->assertHasNoErrors();

    $merchant = Merchant::query()->sole();
    expect($merchant->business_name)->toBe('متجر الياسمين')->and($merchant->created_by)->toBe($admin->id);
    Storage::disk('public')->assertExists($merchant->logo_path);
    $this->assertDatabaseHas('audit_logs', ['event' => 'merchant.created', 'subject_id' => $merchant->id]);
});

test('merchant uploads reject non-image files', function () {
    Storage::fake('public');
    $admin = merchantManagementAdmin();

    Livewire::actingAs($admin)->test(MerchantsIndex::class)
        ->set('logo', UploadedFile::fake()->create('payload.php', 10, 'application/x-php'))
        ->call('save')
        ->assertHasErrors(['logo']);

    expect(Merchant::query()->count())->toBe(0);
});

test('an unauthorized user cannot open or invoke merchant management', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('admin.merchants.index'))->assertForbidden();
    Livewire::actingAs($user)->test(MerchantsIndex::class)->call('create')->assertForbidden();
});

test('archiving a plan preserves existing subscription snapshots', function () {
    $admin = merchantManagementAdmin();
    $plan = MerchantPlan::factory()->create(['name' => 'ذهبية', 'price' => '50.0000']);
    $subscription = MerchantSubscription::factory()->create([
        'merchant_plan_id' => $plan->id,
        'plan_name_snapshot' => 'ذهبية',
        'price_snapshot' => '50.0000',
    ]);

    app(MerchantPlanService::class)->changeStatus($plan, MerchantPlanStatus::Archived, $admin);

    expect($subscription->fresh()->plan_name_snapshot)->toBe('ذهبية')
        ->and($subscription->fresh()->price_snapshot)->toBe('50.0000')
        ->and($plan->fresh()->status)->toBe(MerchantPlanStatus::Archived);
});

test('SYP plans require an explicit historical denomination', function () {
    $admin = merchantManagementAdmin();

    Livewire::actingAs($admin)->test(MerchantPlansIndex::class)
        ->set('name', 'خطة سورية')
        ->set('price', '100000')
        ->set('currencyCode', 'SYP')
        ->set('durationDays', 30)
        ->set('maxPublishedListings', 5)
        ->call('save')
        ->assertHasErrors(['sypDenomination']);

    expect(MerchantPlan::query()->count())->toBe(0);
});
