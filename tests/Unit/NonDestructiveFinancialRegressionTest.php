<?php

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\ExchangeRateType;
use App\Enums\FinancialAccountPurpose;
use App\Enums\InventoryMovementType;
use App\Enums\NormalBalance;
use App\Enums\PaymentMethod;
use App\Enums\SypDenomination;
use App\Models\Account;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingAccountMappingService;
use App\Services\AccountingControlAccountService;
use App\Services\ExchangeRateService;
use App\Services\InventoryLayerService;
use App\Services\InvoiceCreationService;
use App\Services\PaymentService;
use App\Services\ReportCenterService;
use App\Services\ReturnService;
use App\Services\SalesInvoiceDiscountService;
use App\Services\SalesInvoiceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\Support\PaymentIntegrationTestContext;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $connection = DB::connection();
    if ($connection->getDriverName() === 'sqlite') {
        expect($connection->getDatabaseName())->toBe(':memory:');
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    } else {
        expect($connection->getDriverName())->toBe('mysql')
            ->and($connection->getConfig('host'))->toBe('127.0.0.1')
            ->and((string) $connection->getConfig('port'))->toBe('23316')
            ->and($connection->getConfig('url'))->toBeEmpty()
            ->and($connection->getDatabaseName())->toMatch('/^kokilo_final_test_[0-9a-f]{8}$/');
        $identity = $connection->selectOne('SELECT DATABASE() AS selected_database, CURRENT_USER() AS selected_user, @@datadir AS data_directory');
        expect($identity->selected_database)->toBe($connection->getDatabaseName())
            ->and($identity->selected_user)->toStartWith((string) $connection->getConfig('username').'@')
            ->and($identity->data_directory)->toContain('kokilo-dual-1002f7e6f698441c9b6e30e3eb138fcc');
        expect(Schema::hasTable('sales_invoice_discount_allocations'))->toBeTrue();
    }
    DB::beginTransaction();
});

afterEach(function (): void {
    if (DB::transactionLevel() > 0) {
        DB::rollBack(0);
    }
});

/** @return array{SalesInvoice, User, array, Warehouse, ProductVariant} */
function makeNonDestructiveDiscountedSale(string $currency): array
{
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    Permission::findOrCreate('sales.refund', 'web');
    $actor->givePermissionTo('sales.refund');
    $returnsAccount = Account::query()->create([
        'code' => 'NDR-4100', 'name' => 'Test returns', 'type' => AccountType::Revenue, 'normal_balance' => NormalBalance::Debit,
        'is_active' => true, 'allows_posting' => true, 'is_control_account' => false,
    ]);
    app(AccountingAccountMappingService::class)->configure(FinancialAccountPurpose::SalesReturnsAndAllowances->value, $returnsAccount->id, $actor);
    $refundAccount = Account::query()->create([
        'code' => 'NDR-2200', 'name' => 'Test refunds', 'type' => AccountType::Liability, 'normal_balance' => NormalBalance::Credit,
        'is_active' => true, 'allows_posting' => false, 'is_control_account' => true,
    ]);
    app(AccountingControlAccountService::class)->configure(ControlAccountPurpose::CustomerRefundsPayable, $refundAccount, $actor);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '1500.0000', 'price' => '2000.0000']);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '10.0000', 'valuation_quantity' => '10.0000', 'valuation_value' => '15000.0000', 'valuation_currency_code' => 'USD']);
    $receipt = StockMovement::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'type' => InventoryMovementType::Purchase, 'quantity_change' => '10.0000', 'quantity_before' => '0.0000',
        'quantity_after' => '10.0000', 'occurred_at' => now()]);
    app(InventoryLayerService::class)->receive($receipt, '15000.0000', 'USD');
    if ($currency === 'SYP') {
        app(ExchangeRateService::class)->record('SYP', 'USD', '0.006666666666', ExchangeRateType::Accounting, today()->toDateString(), 'Local test rate', $actor);
    }
    $invoice = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), $currency,
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => '2000.0000']], $actor,
        sypDenomination: $currency === 'SYP' ? SypDenomination::New : null);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'Local test discount', (string) Str::uuid());

    return [$invoice, $actor, $context, $warehouse, $variant];
}

it('settles the exact discounted SYP sale without treating the discount as cash', function (): void {
    [$invoice, $actor, $context] = makeNonDestructiveDiscountedSale('SYP');
    $openItem = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail();
    expect($invoice->fresh()->paid_total)->toBe('0.0000')->and($openItem->outstanding_amount)->toBe('1800.0000');
    app(PaymentService::class)->registerInvoicePayment($invoice, $context['syp_cash'], '1800.0000', PaymentMethod::Cash, $actor,
        now()->startOfSecond()->toDateTimeString(), (string) Str::uuid(), SypDenomination::New);
    expect($invoice->fresh()->paid_total)->toBe('1800.0000')->and($openItem->fresh()->outstanding_amount)->toBe('0.0000')
        ->and($context['syp_cash']->fresh()->balance)->toBe('1800.0000');
    foreach (JournalEntry::query()->where('status', 'posted')->get() as $entry) {
        expect(bccomp((string) $entry->lines()->sum('debit'), (string) $entry->lines()->sum('credit'), 4))->toBe(0);
    }
});

it('fully reverses a discounted sale without inventing a refund or profit', function (string $currency): void {
    [$invoice, $actor, , $warehouse, $variant] = makeNonDestructiveDiscountedSale($currency);
    $item = $invoice->items()->firstOrFail();
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$item->id => '1.0000'], $actor, 'Local test return', (string) Str::uuid(), [$item->id => 'sellable']);
    $date = today()->toDateString();
    $openItem = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail();
    expect($return->total)->toBe('1800.0000')->and($return->refund_liability)->toBe('0.0000')
        ->and($invoice->fresh()->paid_total)->toBe('0.0000')->and($openItem->outstanding_amount)->toBe('0.0000')
        ->and((string) InventoryLevel::query()->where('warehouse_id', $warehouse->id)->where('product_variant_id', $variant->id)->value('quantity'))->toBe('10.0000');
    if ($currency === 'USD') {
        $report = app(ReportCenterService::class)->report('product-profitability', $date, $date, 'USD');
        expect($report['warning'])->toBeNull()
            ->and(bcadd('0', (string) $report['rows']->items()[0]->gross_profit, 4))->toBe('0.0000');
    }
})->with(['USD', 'SYP']);

it('allows a full return to refund only the amount actually received', function (): void {
    [$invoice, $actor, $context] = makeNonDestructiveDiscountedSale('SYP');
    app(PaymentService::class)->registerInvoicePayment($invoice, $context['syp_cash'], '1800.0000', PaymentMethod::Cash, $actor,
        now()->startOfSecond()->toDateTimeString(), (string) Str::uuid(), SypDenomination::New);
    $item = $invoice->items()->firstOrFail();
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$item->id => '1.0000'], $actor, 'Local test return', (string) Str::uuid(), [$item->id => 'sellable']);
    expect($return->total)->toBe('1800.0000')->and($return->refund_liability)->toBe('1800.0000')
        ->and($invoice->fresh()->paid_total)->toBe('1800.0000');
});

it('keeps partial-return profitability equal in the screen and export source', function (): void {
    [$invoice, $actor] = makeNonDestructiveDiscountedSale('USD');
    $item = $invoice->items()->firstOrFail();
    $key = (string) Str::uuid();
    $returns = app(ReturnService::class);
    $return = $returns->postSaleReturn($invoice, [$item->id => '0.2500'], $actor, 'Local test return', $key, [$item->id => 'sellable']);
    expect($returns->postSaleReturn($invoice, [$item->id => '0.2500'], $actor, 'Local test return', $key, [$item->id => 'sellable'])->id)->toBe($return->id);
    $date = today()->toDateString();
    $reports = app(ReportCenterService::class);
    $screen = $reports->report('product-profitability', $date, $date, 'USD');
    $export = $reports->exportSource('product-profitability', $date, $date, 'USD');
    $rows = iterator_to_array($export['rows']);
    expect($return->total)->toBe('450.0000')->and($screen['warning'])->toBeNull()
        ->and(bcadd('0', (string) $screen['rows']->items()[0]->gross_profit, 4))->toBe('225.0000')
        ->and(bcadd('0', (string) $rows[0]->gross_profit, 4))->toBe('225.0000');
});

it('refuses reports when a discount allocation points to a different invoice', function (): void {
    [$invoice, $actor, , $warehouse, $variant] = makeNonDestructiveDiscountedSale('USD');
    $other = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => '2000.0000']], $actor);
    app(SalesInvoiceService::class)->post($other, $actor, true);
    DB::table('sales_invoice_discount_allocations')->insert([
        'sales_invoice_discount_id' => $invoice->discounts()->firstOrFail()->id,
        'sales_invoice_item_id' => $other->items()->firstOrFail()->id,
        'amount' => '50.0000', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $date = today()->toDateString();
    $reports = app(ReportCenterService::class);
    $screen = $reports->report('product-profitability', $date, $date, 'USD');
    expect($screen['warning'])->not->toBeNull()->and($screen['rows']->count())->toBe(0)
        ->and(fn () => $reports->exportSource('product-profitability', $date, $date, 'USD'))->toThrow(DomainException::class);
});
