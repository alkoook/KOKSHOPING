<?php

use App\Enums\FinancialAccountPurpose;
use App\Enums\PaymentMethod;
use App\Enums\TreasuryAccountType;
use App\Livewire\Admin\Products\Form as ProductForm;
use App\Livewire\Admin\Setup\Readiness;
use App\Livewire\Admin\Setup\Wizard;
use App\Livewire\Storefront\Checkout;
use App\Models\Account;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingConfiguration;
use App\Models\Category;
use App\Models\DeliveryCompany;
use App\Models\FinancialPeriod;
use App\Models\InventoryLevel;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
use App\Models\TreasuryAccount;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingConfigurationService;
use App\Services\CommercialInitializationService;
use App\Services\CommercialReadinessService;
use App\Services\FinancialPeriodService;
use App\Services\FinancialReadinessService;
use App\Services\StandardChartSetupService;
use App\Services\StorefrontTreasurySetupService;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;

function phaseOneAdmin(): User
{
    test()->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole('Super Admin');

    return $admin;
}

function phaseOneFinancialSetup(User $admin): void
{
    app(CommercialInitializationService::class)->initialize($admin);
    app(AccountingConfigurationService::class)->setFunctionalCurrency('USD', $admin);
    app(AccountingConfigurationService::class)->activate($admin);
    app(FinancialPeriodService::class)->create('فترة الاختبار المعتمدة', today()->subDay()->toDateString(), today()->addMonth()->toDateString(), $admin);
}

test('a product can be created and published before any accounting or treasury setup', function () {
    $admin = phaseOneAdmin();
    $category = Category::factory()->create(['is_active' => true]);

    Livewire::actingAs($admin)->test(ProductForm::class)
        ->set('name', 'منتج منشور دون محاسبة')
        ->set('slug', 'public-before-accounting')
        ->set('sku', 'PRE-ACCOUNTING-1')
        ->set('categoryId', $category->id)
        ->set('price', '10.0000')
        ->set('priceSyp', '12500.0000')
        ->set('status', 'active')
        ->set('compareAtPrice', null)
        ->call('save')->assertHasNoErrors();

    $product = Product::query()->where('slug', 'public-before-accounting')->firstOrFail();
    expect(Account::query()->count())->toBe(0)
        ->and(FinancialPeriod::query()->count())->toBe(0)
        ->and(TreasuryAccount::query()->count())->toBe(0)
        ->and($product->cost)->toBe('0.0000')
        ->and($product->price_syp)->toBe('12500.0000')
        ->and($product->compare_at_price)->toBeNull();
    $this->get(route('storefront.home'))->assertOk()->assertSee('منتج منشور دون محاسبة');
    $this->get(route('storefront.products.show', $product))->assertOk()->assertDontSee('<del>', false);
});

test('checkout with complete customer input creates an order without accounting setup or treasury balances', function () {
    $product = Product::factory()->create();
    $variant = ProductVariant::factory()->for($product)->create();
    $warehouse = Warehouse::factory()->create(['code' => 'MAIN']);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '5.0000', 'reserved_quantity' => '0.0000']);
    Setting::query()->create(['key' => 'currency.default', 'value' => 'USD', 'type' => 'string', 'group' => 'finance', 'is_public' => true]);
    Setting::query()->updateOrCreate(['key' => 'storefront.sham_cash_destination'], ['value' => 'TEST-ACCOUNT', 'type' => 'string', 'group' => 'storefront', 'is_public' => true]);
    $shipping = ShippingMethod::query()->create(['name' => 'توصيل تجريبي', 'is_active' => true]);
    $area = ShippingArea::query()->create(['shipping_method_id' => $shipping->id, 'name' => 'دمشق', 'price' => '2.0000', 'currency_code' => 'USD', 'is_active' => true]);
    $this->withSession(['storefront.cart' => [$variant->id => 1]]);

    Livewire::test(Checkout::class)
        ->set('name', 'أحمد محمد علي')->set('phone', '0944123456')
        ->set('address', 'دمشق شارع النصر بناء 12')
        ->set('shippingMethodId', $shipping->id)->set('shippingAreaId', $area->id)
        ->set('paymentMethod', 'sham_cash')->set('paymentReference', 'SC-1234')
        ->call('submit')->assertHasNoErrors();

    expect(Order::query()->count())->toBe(1)
        ->and(PaymentAttempt::query()->count())->toBe(1)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and(FinancialPeriod::query()->count())->toBe(0);
});

test('customers see a generic store setup message rather than accounting mapping details', function () {
    $variant = ProductVariant::factory()->create();
    $this->withSession(['storefront.cart' => [$variant->id => 1]]);

    $this->get(route('storefront.checkout'))
        ->assertSee(__('setup.errors.checkout'))
        ->assertDontSee('دليل الحسابات والربط القياسي')
        ->assertDontSee('ربط الحساب المطلوب');
});

test('checkout ignores an unrelated missing accounting mapping while sales posting still checks its own mappings', function () {
    $admin = phaseOneAdmin();
    phaseOneFinancialSetup($admin);
    AccountingAccountMapping::query()->where('purpose', FinancialAccountPurpose::PurchaseRelatedExpenses->value)->delete();
    $product = Product::factory()->create();
    $variant = ProductVariant::factory()->for($product)->create();
    $warehouse = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '5.0000', 'reserved_quantity' => '0.0000']);
    Setting::query()->updateOrCreate(['key' => 'currency.default'], ['value' => 'USD', 'type' => 'string', 'group' => 'finance', 'is_public' => true]);
    $company = DeliveryCompany::query()->create(['name' => 'شركة توصيل تجريبية', 'is_active' => true]);
    $shipping = ShippingMethod::query()->create(['name' => 'توصيل تجريبي', 'is_active' => true, 'delivery_company_id' => $company->id]);
    $area = ShippingArea::query()->create(['shipping_method_id' => $shipping->id, 'name' => 'دمشق', 'price' => '2.0000', 'currency_code' => 'USD', 'is_active' => true]);
    $this->withSession(['storefront.cart' => [$variant->id => 1]]);

    expect(collect(app(CommercialReadinessService::class)->incomplete()['financial'])->pluck('key')->all())
        ->toContain('mapping_'.FinancialAccountPurpose::PurchaseRelatedExpenses->value);
    expect(app(CommercialReadinessService::class)->checkoutBlockers(PaymentMethod::CashOnDelivery))->toBe([]);
    expect(app(FinancialReadinessService::class)->assess('sales_invoice', today()->toDateString(), 'USD')['missing_configuration'])->toBe([]);
    Livewire::test(Checkout::class)
        ->set('name', 'أحمد محمد علي')->set('phone', '0944123456')
        ->set('address', 'دمشق شارع النصر بناء 12')
        ->set('shippingMethodId', $shipping->id)->set('shippingAreaId', $area->id)
        ->set('paymentMethod', 'cash_on_delivery')
        ->call('submit')->assertHasNoErrors();

    expect(Order::query()->count())->toBe(1)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and(TreasuryAccount::query()->count())->toBe(0);
});

test('financial posting still refuses a missing sales mapping after order creation is allowed', function () {
    $admin = phaseOneAdmin();
    phaseOneFinancialSetup($admin);
    AccountingAccountMapping::query()->where('purpose', FinancialAccountPurpose::ProductSalesRevenue->value)->delete();

    $missing = app(FinancialReadinessService::class)->assess('sales_invoice', today()->toDateString(), 'USD')['missing_configuration'];

    expect($missing)->toContain('ربط الحساب المطلوب: '.FinancialAccountPurpose::ProductSalesRevenue->label());
});

test('authorized readiness action adds missing standard mappings and preserves an invalid existing optional mapping', function () {
    $admin = phaseOneAdmin();
    $purpose = FinancialAccountPurpose::PurchaseRelatedExpenses;
    $account = Account::query()->create([
        'code' => 'EXISTING-OPTIONAL', 'name' => 'حساب قائم غير نشط', 'type' => $purpose->accountType(),
        'normal_balance' => $purpose->normalBalance(), 'is_active' => false,
        'allows_posting' => true, 'is_control_account' => false,
    ]);
    AccountingAccountMapping::query()->create(['purpose' => $purpose, 'account_id' => $account->id, 'configured_by' => $admin->id]);

    Livewire::actingAs($admin)->test(Readiness::class)
        ->assertSee($purpose->label())->assertSee('الحساب غير نشط')
        ->call('initializeMissingStandard')->assertHasErrors(['confirmStandard'])
        ->set('confirmStandard', true)->call('initializeMissingStandard')->assertHasNoErrors();

    expect(AccountingAccountMapping::query()->where('purpose', $purpose->value)->value('account_id'))->toBe($account->id)
        ->and(Account::query()->findOrFail($account->id)->is_active)->toBeFalse()
        ->and(collect(app(CommercialReadinessService::class)->incomplete()['financial'])->pluck('key')->all())
        ->toContain('mapping_'.$purpose->value);
    expect(app(StandardChartSetupService::class)->provision($admin)['created'])->toBe(0);
});

test('wizard requires explicit confirmations and repeats without accounts periods or treasuries duplicates', function () {
    $admin = phaseOneAdmin();
    $wizard = Livewire::actingAs($admin)->test(Wizard::class);
    $wizard->call('initializeStandard')->assertHasErrors(['confirmStandard']);
    $wizard->set('confirmStandard', true)->call('initializeStandard')->assertHasNoErrors()->assertSet('step', 2);
    $wizard->call('saveCurrency')->assertHasErrors(['functionalCurrencyCode', 'confirmCurrency']);
    $wizard->set('functionalCurrencyCode', 'USD')->set('confirmCurrency', true)->call('saveCurrency')->assertHasNoErrors()->assertSet('step', 3);
    $wizard->call('savePeriod')->assertHasErrors(['periodName', 'periodStartsOn', 'periodEndsOn', 'confirmPeriod']);
    $wizard->set('periodName', 'فترة معتمدة')->set('periodStartsOn', today()->subDay()->toDateString())
        ->set('periodEndsOn', today()->addMonth()->toDateString())->set('confirmPeriod', true)
        ->call('savePeriod')->assertHasNoErrors()->assertSet('step', 4);
    $wizard->set('treasuryCurrency', 'USD')->set('treasuryType', 'cashbox')->set('confirmTreasury', true)
        ->call('enableTreasury')->assertHasNoErrors()->assertSet('step', 5);
    $wizard->call('skipOpening')->assertSet('step', 6);

    $counts = [Account::query()->count(), FinancialPeriod::query()->count(), TreasuryAccount::query()->count()];
    Livewire::actingAs($admin)->test(Wizard::class)
        ->set('confirmStandard', true)->call('initializeStandard')
        ->set('functionalCurrencyCode', 'USD')->set('confirmCurrency', true)->call('saveCurrency')
        ->set('periodName', 'فترة معتمدة')->set('periodStartsOn', today()->subDay()->toDateString())
        ->set('periodEndsOn', today()->addMonth()->toDateString())->set('confirmPeriod', true)->call('savePeriod')
        ->set('treasuryCurrency', 'USD')->set('treasuryType', 'cashbox')->set('confirmTreasury', true)
        ->call('enableTreasury')->assertHasNoErrors();

    expect([Account::query()->count(), FinancialPeriod::query()->count(), TreasuryAccount::query()->count()])->toBe($counts)
        ->and(TreasuryAccount::query()->firstOrFail()->balance)->toBe('0.0000');
});

test('wizard reuses an explicitly selected open period and preserves activated accounting configuration', function () {
    $admin = phaseOneAdmin();
    phaseOneFinancialSetup($admin);
    $period = FinancialPeriod::query()->firstOrFail();
    $configuration = AccountingConfiguration::query()->firstOrFail();
    $activatedAt = $configuration->activated_at?->toDateTimeString();
    $activatedBy = $configuration->activated_by;

    Livewire::actingAs($admin)->test(Wizard::class)
        ->set('confirmStandard', true)->call('initializeStandard')
        ->set('functionalCurrencyCode', 'USD')->set('confirmCurrency', true)->call('saveCurrency')
        ->assertSet('step', 3)->assertSee($period->name)
        ->set('existingPeriodId', (string) $period->id)->set('confirmPeriod', true)
        ->call('savePeriod')->assertHasNoErrors()->assertSet('step', 4);

    expect(FinancialPeriod::query()->count())->toBe(1);
    expect($configuration->refresh()->functional_currency_code)->toBe('USD')
        ->and($configuration->activated_at?->toDateTimeString())->toBe($activatedAt)
        ->and($configuration->activated_by)->toBe($activatedBy);
});

test('wizard reports the existing overlapping period by name without creating another period', function () {
    $admin = phaseOneAdmin();
    phaseOneFinancialSetup($admin);
    $period = FinancialPeriod::query()->firstOrFail();

    Livewire::actingAs($admin)->test(Wizard::class)
        ->set('confirmStandard', true)->call('initializeStandard')
        ->set('functionalCurrencyCode', 'USD')->set('confirmCurrency', true)->call('saveCurrency')
        ->set('periodName', 'فترة أخرى')->set('periodStartsOn', today()->toDateString())
        ->set('periodEndsOn', today()->addDays(3)->toDateString())->set('confirmPeriod', true)
        ->call('savePeriod')->assertHasErrors(['periodStartsOn'])
        ->assertSee('تتداخل التواريخ');

    expect(FinancialPeriod::query()->count())->toBe(1);
});

test('wizard refuses a period that was closed after selection', function () {
    $admin = phaseOneAdmin();
    phaseOneFinancialSetup($admin);
    $period = FinancialPeriod::query()->firstOrFail();
    $wizard = Livewire::actingAs($admin)->test(Wizard::class)
        ->set('confirmStandard', true)->call('initializeStandard')
        ->set('functionalCurrencyCode', 'USD')->set('confirmCurrency', true)->call('saveCurrency')
        ->set('existingPeriodId', (string) $period->id)->set('confirmPeriod', true);
    $period->update(['status' => 'soft_closed']);

    $wizard->call('savePeriod')->assertHasErrors(['existingPeriodId'])
        ->assertSee(__('setup.errors.period_not_open'));
    expect(FinancialPeriod::query()->count())->toBe(1);
});

test('each selected storefront treasury type reuses one correct ledger account without courier accounts', function () {
    $admin = phaseOneAdmin();
    phaseOneFinancialSetup($admin);
    $setup = app(StorefrontTreasurySetupService::class);

    foreach ([TreasuryAccountType::Cashbox, TreasuryAccountType::Wallet, TreasuryAccountType::Bank] as $type) {
        $first = $setup->enable('USD', $type, $admin);
        $second = $setup->enable('USD', $type, $admin);
        expect($second->id)->toBe($first->id)
            ->and($first->ledgerAccount?->is_control_account)->toBeTrue()
            ->and($first->refresh()->balance)->toBe('0.0000');
    }

    expect(TreasuryAccount::query()->count())->toBe(3)
        ->and(TreasuryAccount::query()->where('type', TreasuryAccountType::Courier)->count())->toBe(0)
        ->and(TreasuryAccount::query()->pluck('ledger_account_id')->unique()->count())->toBe(3);
});

test('a conflicting ledger code blocks treasury creation without partial records', function () {
    $admin = phaseOneAdmin();
    phaseOneFinancialSetup($admin);
    Account::query()->create([
        'code' => 'KOK-T-CASH-USD', 'name' => 'حساب متعارض', 'type' => 'expense',
        'normal_balance' => 'debit', 'is_active' => true, 'allows_posting' => true, 'is_control_account' => false,
    ]);

    expect(fn () => app(StorefrontTreasurySetupService::class)->enable('USD', TreasuryAccountType::Cashbox, $admin))
        ->toThrow(DomainException::class, 'رمز الحساب');
    expect(TreasuryAccount::query()->count())->toBe(0);
});

test('wizard will not replace a previously chosen functional currency', function () {
    $admin = phaseOneAdmin();
    app(CommercialInitializationService::class)->initialize($admin);
    app(AccountingConfigurationService::class)->setFunctionalCurrency('SYP', $admin);

    Livewire::actingAs($admin)->test(Wizard::class)
        ->set('confirmStandard', true)->call('initializeStandard')
        ->set('functionalCurrencyCode', 'USD')->set('confirmCurrency', true)
        ->call('saveCurrency')->assertHasErrors(['functionalCurrencyCode']);

    expect(AccountingConfiguration::query()->firstOrFail()->functional_currency_code)->toBe('SYP');
});

test('an existing unmapped wallet must be selected explicitly before linking Sham Cash', function () {
    $admin = phaseOneAdmin();
    phaseOneFinancialSetup($admin);
    $ledger = Account::query()->create([
        'code' => 'EXISTING-WALLET-USD', 'name' => 'محفظة قائمة', 'type' => 'asset',
        'normal_balance' => 'debit', 'is_active' => true, 'allows_posting' => false, 'is_control_account' => true,
    ]);
    $wallet = TreasuryAccount::query()->create([
        'name' => 'محفظة قائمة', 'type' => TreasuryAccountType::Wallet, 'fund_ownership' => 'platform',
        'currency_code' => 'USD', 'ledger_account_id' => $ledger->id, 'created_by' => $admin->id,
    ]);

    $setup = app(StorefrontTreasurySetupService::class);
    expect(fn () => $setup->enable('USD', TreasuryAccountType::Wallet, $admin))
        ->toThrow(DomainException::class, 'الخزينة المختارة');
    expect($setup->enable('USD', TreasuryAccountType::Wallet, $admin, $wallet->id)->id)->toBe($wallet->id)
        ->and(TreasuryAccount::query()->count())->toBe(1);
});

test('an optional opening balance is posted once only after explicit input and confirmation', function () {
    $admin = phaseOneAdmin();
    $wizard = Livewire::actingAs($admin)->test(Wizard::class)
        ->set('confirmStandard', true)->call('initializeStandard')
        ->set('functionalCurrencyCode', 'USD')->set('confirmCurrency', true)->call('saveCurrency')
        ->set('periodName', 'فترة الافتتاح')->set('periodStartsOn', today()->subDay()->toDateString())
        ->set('periodEndsOn', today()->addMonth()->toDateString())->set('confirmPeriod', true)->call('savePeriod')
        ->set('treasuryCurrency', 'USD')->set('treasuryType', 'cashbox')->set('confirmTreasury', true)
        ->call('enableTreasury')->assertSet('step', 5);
    $account = TreasuryAccount::query()->firstOrFail();
    $capital = Account::query()->where('name', 'رأس المال')->firstOrFail();

    $wizard->set('openingTreasuryId', (string) $account->id)->set('openingOffsetAccountId', (string) $capital->id)
        ->set('openingAmount', '100.0000')->set('openingDate', today()->toDateString())
        ->call('saveOpening')->assertHasErrors(['confirmOpening']);
    expect(TreasuryMovement::query()->count())->toBe(0);

    $wizard->set('confirmOpening', true)->call('saveOpening')->assertHasNoErrors()->assertSet('step', 6);
    $wizard->call('goBack')->call('saveOpening')->assertHasNoErrors();
    expect($account->refresh()->balance)->toBe('100.0000')
        ->and(TreasuryMovement::query()->count())->toBe(1)
        ->and(JournalEntry::query()->count())->toBe(1);
});

test('readiness lists missing settings in an empty system and clears after explicit setup', function () {
    $admin = phaseOneAdmin();
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
    $readiness = app(CommercialReadinessService::class);
    $empty = $readiness->incomplete();
    expect(collect($empty['financial'])->pluck('key')->all())->toContain('mapping_product_sales_revenue', 'functional_currency', 'period')
        ->and(collect($empty['commercial'])->pluck('key')->all())->toContain('warehouse', 'shipping');
    $this->actingAs($admin)->get(route('admin.setup.readiness'))->assertOk()->assertSee('نشر المنتجات لا يتوقف');

    phaseOneFinancialSetup($admin);
    Setting::query()->updateOrCreate(['key' => 'currency.default'], ['value' => 'USD', 'type' => 'string', 'group' => 'finance', 'is_public' => true]);
    Setting::query()->updateOrCreate(['key' => 'storefront.sham_cash_destination'], ['value' => 'TEST-ACCOUNT', 'type' => 'string', 'group' => 'storefront', 'is_public' => true]);
    app(StorefrontTreasurySetupService::class)->enable('USD', TreasuryAccountType::Cashbox, $admin);
    app(StorefrontTreasurySetupService::class)->enable('USD', TreasuryAccountType::Wallet, $admin);
    $method = ShippingMethod::query()->create(['name' => 'توصيل فعال', 'is_active' => true]);
    ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'دمشق', 'price' => '0.0000', 'currency_code' => 'USD', 'is_active' => true]);

    expect(app(CommercialReadinessService::class)->incomplete())->toBe(['technical' => [], 'financial' => [], 'commercial' => []]);
});

test('non super admin cannot open or execute the setup wizard', function () {
    phaseOneAdmin();
    $sales = User::factory()->create(['is_active' => true]);
    $sales->assignRole('Sales');

    $this->actingAs($sales)->get(route('admin.setup.index'))->assertForbidden();
    $this->actingAs($sales)->get(route('admin.setup.readiness'))->assertForbidden();
    Livewire::actingAs($sales)->test(Wizard::class)->assertForbidden();
});

test('comparison prices are optional and only higher values display a discount', function () {
    $admin = phaseOneAdmin();
    $category = Category::factory()->create();

    foreach ([['sku' => 'CMP-LOW', 'compare' => '8.0000'], ['sku' => 'CMP-HIGH', 'compare' => '15.0000']] as $case) {
        Livewire::actingAs($admin)->test(ProductForm::class)
            ->set('name', 'منتج '.$case['sku'])->set('slug', strtolower($case['sku']))
            ->set('sku', $case['sku'])->set('categoryId', $category->id)
            ->set('cost', '5.0000')->set('price', '10.0000')
            ->set('compareAtPrice', $case['compare'])->set('status', 'active')
            ->call('save')->assertHasNoErrors();
    }

    $low = Product::query()->where('slug', 'cmp-low')->firstOrFail();
    $high = Product::query()->where('slug', 'cmp-high')->firstOrFail();
    $this->get(route('storefront.products.show', $low))->assertOk()->assertDontSee('<del>', false);
    $this->get(route('storefront.products.show', $high))->assertOk()->assertSee('<del>', false);
    $cards = $this->get(route('storefront.categories.show', $category))->assertOk()->getContent();
    expect(substr_count($cards, 'class="store-product-badge"'))->toBe(1);
});
