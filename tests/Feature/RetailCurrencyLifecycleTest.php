<?php

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\DocumentStatus;
use App\Enums\ExchangeRateType;
use App\Enums\FinancialAccountPurpose;
use App\Enums\NormalBalance;
use App\Enums\PaymentMethod;
use App\Enums\SypDenomination;
use App\Models\Account;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\InventoryCostLayer;
use App\Models\InventoryLevel;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingAccountMappingService;
use App\Services\AccountingControlAccountService;
use App\Services\AccountingReportService;
use App\Services\ExchangeRateService;
use App\Services\ExpensePostingService;
use App\Services\InvoiceCreationService;
use App\Services\PaymentService;
use App\Services\PurchaseInvoiceService;
use App\Services\ReturnService;
use App\Services\SalesInvoiceService;
use App\Services\TreasuryService;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\Support\PaymentIntegrationTestContext;

test('four retail currency combinations preserve historical valuation, settlements, returns, and USD profit', function (string $purchaseCurrency, string $saleCurrency) {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    foreach (['sales.refund', 'purchases.return', 'expenses.manage'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    $rate = app(ExchangeRateService::class)->record('SYP', 'USD', '0.010000000000', ExchangeRateType::Accounting, today()->toDateString(), 'Retail test fixture', $actor);
    $treasury = app(TreasuryService::class);
    $treasury->deposit($context['usd_cash'], '100.0000', today()->toDateString(), $context['capital'], $actor, (string) Str::uuid());
    $treasury->deposit($context['syp_cash'], '10000.0000', today()->toDateString(), $context['capital'], $actor, (string) Str::uuid(), $rate, SypDenomination::New);

    $returnsAccount = Account::query()->create(['code' => 'RC-4100', 'name' => 'Returns', 'type' => AccountType::Revenue, 'normal_balance' => NormalBalance::Debit, 'is_active' => true, 'allows_posting' => true, 'is_control_account' => false]);
    $refundAccount = Account::query()->create(['code' => 'RC-2200', 'name' => 'Refund liability', 'type' => AccountType::Liability, 'normal_balance' => NormalBalance::Credit, 'is_active' => true, 'allows_posting' => false, 'is_control_account' => true]);
    app(AccountingAccountMappingService::class)->configure(FinancialAccountPurpose::SalesReturnsAndAllowances->value, $returnsAccount->id, $actor);
    app(AccountingControlAccountService::class)->configure(ControlAccountPurpose::CustomerRefundsPayable, $refundAccount, $actor);

    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => null, 'track_inventory' => true]);
    $variant->product->update(['track_inventory' => true]);
    $purchaseDenomination = $purchaseCurrency === 'SYP' ? SypDenomination::New : null;
    $saleDenomination = $saleCurrency === 'SYP' ? SypDenomination::New : null;
    $invoices = app(InvoiceCreationService::class);
    $purchase = $invoices->createPurchase(Supplier::factory()->create(), $warehouse, today()->toDateString(), $purchaseCurrency, [
        ['variant_id' => $variant->id, 'quantity' => '10.0000', 'unit_cost' => $purchaseCurrency === 'USD' ? '8.0000' : '800.0000'],
    ], $actor, sypDenomination: $purchaseDenomination);
    app(PurchaseInvoiceService::class)->post($purchase, $actor, true);
    $laterPurchase = $invoices->createPurchase(Supplier::factory()->create(), $warehouse, today()->toDateString(), $purchaseCurrency, [
        ['variant_id' => $variant->id, 'quantity' => '10.0000', 'unit_cost' => $purchaseCurrency === 'USD' ? '12.0000' : '1200.0000'],
    ], $actor, sypDenomination: $purchaseDenomination);
    app(PurchaseInvoiceService::class)->post($laterPurchase, $actor, true);
    $level = InventoryLevel::query()->where('warehouse_id', $warehouse->id)->where('product_variant_id', $variant->id)->firstOrFail();
    expect($level->valuation_quantity)->toBe('20.0000')->and($level->valuation_value)->toBe('200.0000');

    $sale = $invoices->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), $saleCurrency, [
        ['variant_id' => $variant->id, 'quantity' => '4.0000', 'unit_price' => $saleCurrency === 'USD' ? '15.0000' : '1500.0000'],
    ], $actor, sypDenomination: $saleDenomination);
    app(SalesInvoiceService::class)->post($sale, $actor, true);
    expect($level->fresh()->quantity)->toBe('16.0000')->and($level->fresh()->valuation_value)->toBe('168.0000');

    $payments = app(PaymentService::class);
    $purchaseCash = $purchaseCurrency === 'USD' ? $context['usd_cash'] : $context['syp_cash'];
    $saleCash = $saleCurrency === 'USD' ? $context['usd_cash'] : $context['syp_cash'];
    $payments->registerInvoicePayment($purchase, $purchaseCash, $purchaseCurrency === 'USD' ? '40.0000' : '4000.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid(), $purchaseDenomination);
    $payments->registerInvoicePayment($sale, $saleCash, $saleCurrency === 'USD' ? '30.0000' : '3000.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid(), $saleDenomination);

    $returns = app(ReturnService::class);
    $saleItemId = $sale->items->first()->id;
    $saleReturn = $returns->postSaleReturn($sale, [$saleItemId => '1.0000'], $actor, 'Inspected sellable return', (string) Str::uuid(), [$saleItemId => 'sellable']);
    $purchaseItemId = $purchase->items->first()->id;
    $purchaseReturn = $returns->postPurchaseReturn($purchase, [$purchaseItemId => '1.0000'], $actor, 'Inspected supplier return', (string) Str::uuid());
    expect($saleReturn->total)->toBe($saleCurrency === 'USD' ? '15.0000' : '1500.0000')
        ->and($purchaseReturn->total)->toBe($purchaseCurrency === 'USD' ? '8.0000' : '800.0000')
        ->and($saleReturn->items->first()->functional_cost)->toBe('8.0000')
        ->and($purchaseReturn->items->first()->functional_cost)->toBe('8.0000')
        ->and($level->fresh()->quantity)->toBe('16.0000')->and($level->fresh()->valuation_value)->toBe('168.0000');

    $expenseAccount = Account::query()->create(['code' => 'RC-5300', 'name' => 'Operating expense', 'type' => AccountType::Expense, 'normal_balance' => NormalBalance::Debit, 'is_active' => true, 'allows_posting' => true, 'is_control_account' => false]);
    $category = ExpenseCategory::factory()->create();
    app(ExpensePostingService::class)->configureCategory($category, $expenseAccount, $actor);
    $expense = Expense::factory()->create(['expense_category_id' => $category->id, 'status' => DocumentStatus::Draft, 'amount' => '5.0000', 'currency' => 'USD', 'created_by' => $actor->id]);
    app(ExpensePostingService::class)->postCash($expense, $context['usd_cash'], $actor);

    $trial = app(AccountingReportService::class)->trialBalance(today()->startOfYear()->toDateString(), today()->toDateString(), 'USD');
    expect(app(AccountingReportService::class)->ledger(Account::query()->where('code', 'T-4100')->firstOrFail()->id, today()->toDateString(), today()->toDateString(), 'USD')->total())->toBe(1);
    expect(app(AccountingReportService::class)->incomeStatement($trial))->toMatchArray(['revenue' => '45.0000', 'expenses' => '29.0000', 'net_income' => '16.0000']);
    expect(app(AccountingReportService::class)->balanceSheet(today()->toDateString(), 'USD', $trial)['difference'])->toBe('0.0000');
    expect(OpenItem::query()->where('source_type', $sale->getMorphClass())->where('source_id', $sale->id)->value('outstanding_amount'))->toBe($saleCurrency === 'USD' ? '15.0000' : '1500.0000');
    expect(OpenItem::query()->where('source_type', $purchase->getMorphClass())->where('source_id', $purchase->id)->value('outstanding_amount'))->toBe($purchaseCurrency === 'USD' ? '32.0000' : '3200.0000');
    foreach (JournalEntry::query()->with('lines')->get() as $entry) {
        expect($entry->lines->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->debit, 4), '0.0000'))
            ->toBe($entry->lines->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->credit, 4), '0.0000'));
    }
    app(ExchangeRateService::class)->record('SYP', 'USD', '0.020000000000', ExchangeRateType::Accounting, today()->addDay()->toDateString(), 'Later retail rate fixture', $actor);
    expect(JournalEntry::query()->where('posting_type', 'purchase_invoice.recognition')->firstOrFail()->lines()->where('exchange_rate_id', $rate->id)->exists())->toBe($purchaseCurrency === 'SYP');
    expect(JournalEntry::query()->where('posting_type', 'sales_invoice.recognition')->firstOrFail()->lines()->where('exchange_rate_id', $rate->id)->exists())->toBe($saleCurrency === 'SYP');
    if ($purchaseCurrency === 'SYP') {
        expect(JournalEntry::query()->where('posting_type', 'purchase_invoice.recognition')->firstOrFail()->lines()->where('exchange_rate_id', $rate->id)->firstOrFail()->exchange_rate_snapshot)->toBe('0.010000000000');
        expect(InventoryCostLayer::query()->where('purchase_invoice_item_id', $purchase->items->first()->id)->firstOrFail()->exchange_rate_snapshot)->toBe('0.010000000000');
    }
    if ($saleCurrency === 'SYP') {
        expect(JournalEntry::query()->where('posting_type', 'sales_invoice.recognition')->firstOrFail()->lines()->where('exchange_rate_id', $rate->id)->firstOrFail()->exchange_rate_snapshot)->toBe('0.010000000000');
    }
})->with([
    'USD purchase / USD sale' => ['USD', 'USD'],
    'USD purchase / SYP sale' => ['USD', 'SYP'],
    'SYP purchase / USD sale' => ['SYP', 'USD'],
    'SYP purchase / SYP sale' => ['SYP', 'SYP'],
]);

test('FIFO uses the oldest SYP purchase layer across two sales without supplier prepayment', function () {
    $actor = User::factory()->create();
    PaymentIntegrationTestContext::configure($actor);
    app(ExchangeRateService::class)->record('SYP', 'USD', '0.010000000000', ExchangeRateType::Accounting,
        today()->toDateString(), 'سعر اختبار ثابت للعملة الجديدة', $actor);

    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => null, 'track_inventory' => true]);
    $variant->product->update(['track_inventory' => true]);
    $supplier = Supplier::factory()->create();
    $customer = Customer::factory()->create();
    $invoices = app(InvoiceCreationService::class);

    $firstPurchase = $invoices->createPurchase($supplier, $warehouse, today()->toDateString(), 'SYP', [
        ['variant_id' => $variant->id, 'quantity' => '100.0000', 'unit_cost' => '350.0000'],
    ], $actor, sypDenomination: SypDenomination::New);
    app(PurchaseInvoiceService::class)->post($firstPurchase, $actor, true);
    $firstSale = $invoices->createSale($customer, $warehouse, today()->toDateString(), 'USD', [
        ['variant_id' => $variant->id, 'quantity' => '90.0000', 'unit_price' => '5.0000'],
    ], $actor);
    app(SalesInvoiceService::class)->post($firstSale, $actor, true);

    $secondPurchase = $invoices->createPurchase($supplier, $warehouse, today()->toDateString(), 'SYP', [
        ['variant_id' => $variant->id, 'quantity' => '100.0000', 'unit_cost' => '400.0000'],
    ], $actor, sypDenomination: SypDenomination::New);
    app(PurchaseInvoiceService::class)->post($secondPurchase, $actor, true);

    $level = InventoryLevel::query()->where('warehouse_id', $warehouse->id)
        ->where('product_variant_id', $variant->id)->firstOrFail();
    expect($level->quantity)->toBe('110.0000')
        ->and($level->valuation_value)->toBe('435.0000')
        ->and(InventoryCostLayer::query()->where('purchase_invoice_item_id', $firstPurchase->items->first()->id)->value('remaining_quantity'))->toBe('10.0000')
        ->and(InventoryCostLayer::query()->where('purchase_invoice_item_id', $secondPurchase->items->first()->id)->value('remaining_quantity'))->toBe('100.0000');

    $secondSale = $invoices->createSale($customer, $warehouse, today()->toDateString(), 'USD', [
        ['variant_id' => $variant->id, 'quantity' => '20.0000', 'unit_price' => '5.0000'],
    ], $actor);
    app(SalesInvoiceService::class)->post($secondSale, $actor, true);

    expect($secondSale->fresh()->cost_total)->toBe('75.0000')
        ->and($level->fresh()->quantity)->toBe('90.0000')
        ->and($level->fresh()->valuation_value)->toBe('360.0000')
        ->and(OpenItem::query()->where('source_type', $firstPurchase->getMorphClass())->where('source_id', $firstPurchase->id)->value('outstanding_amount'))->toBe('35000.0000')
        ->and(OpenItem::query()->where('source_type', $secondPurchase->getMorphClass())->where('source_id', $secondPurchase->id)->value('outstanding_amount'))->toBe('40000.0000');
    foreach (JournalEntry::query()->with('lines')->get() as $entry) {
        expect($entry->lines->reduce(fn (string $sum, $line): string => bcadd($sum, (string) $line->debit, 4), '0.0000'))
            ->toBe($entry->lines->reduce(fn (string $sum, $line): string => bcadd($sum, (string) $line->credit, 4), '0.0000'));
    }
});
