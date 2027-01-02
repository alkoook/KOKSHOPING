<?php

use App\Enums\DocumentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Customer;
use App\Models\DeliveryCompanyCollection;
use App\Models\DeliveryCompanySettlement;
use App\Models\InventoryLevel;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\Supplier;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Services\AccountingReportService;
use Database\Seeders\QuickDemoSeeder;
use Illuminate\Support\Facades\DB;

test('quick demo uses real accounting workflows and remains unchanged on rerun', function () {
    config()->set('kokshoping.admin.email', 'quick-demo-admin@example.test');
    config()->set('kokshoping.admin.password', 'QuickDemoOnly!2026');
    config()->set('kokshoping.admin.name', 'مدير العرض التجريبي');

    app(QuickDemoSeeder::class)->run();
    expect(Supplier::query()->where('code', 'like', 'QD-SUP-%')->count())->toBe(2)
        ->and(Customer::query()->where('code', 'like', 'QD-CUS-%')->count())->toBe(3)
        ->and(Product::query()->where('slug', 'like', 'quick-demo-%')->count())->toBe(3)
        ->and(PurchaseInvoice::query()->where('supplier_invoice_number', 'like', 'QD-PI-%')->where('status', DocumentStatus::Posted)->count())->toBe(3)
        ->and(SalesInvoice::query()->where('notes', 'like', 'KOKILO-QUICK-DEMO-SALE-%')->where('status', DocumentStatus::Posted)->count())->toBe(2)
        ->and(Order::query()->where('notes', 'like', 'KOKILO-QUICK-DEMO-ORDER-%')->count())->toBe(5)
        ->and(DeliveryCompanyCollection::query()->count())->toBe(1)
        ->and(DeliveryCompanySettlement::query()->count())->toBe(1);

    foreach ([OrderStatus::Pending, OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::Delivered] as $status) {
        expect(Order::query()->where('notes', 'like', 'KOKILO-QUICK-DEMO-ORDER-%')->where('status', $status)->count())->toBe(1);
    }
    expect(PurchaseInvoice::query()->where('supplier_invoice_number', 'QD-PI-1')->value('payment_status'))->toBe(PaymentStatus::Unpaid)
        ->and(PurchaseInvoice::query()->where('supplier_invoice_number', 'QD-PI-2')->value('payment_status'))->toBe(PaymentStatus::PartiallyPaid)
        ->and(PurchaseInvoice::query()->where('supplier_invoice_number', 'QD-PI-3')->value('payment_status'))->toBe(PaymentStatus::Paid);
    $delivered = Order::query()->where('status', OrderStatus::Delivered)->where('notes', 'like', 'KOKILO-QUICK-DEMO-ORDER-%')->firstOrFail();
    expect(SalesInvoice::query()->where('notes', 'KOKILO-QUICK-DEMO-SALE-1')->value('payment_status'))->toBe(PaymentStatus::Unpaid)
        ->and(SalesInvoice::query()->where('notes', 'KOKILO-QUICK-DEMO-SALE-2')->value('payment_status'))->toBe(PaymentStatus::Paid)
        ->and(SalesInvoice::query()->where('order_id', $delivered->id)->value('payment_status'))->toBe(PaymentStatus::Paid);
    foreach (['QD-LAMP-STD' => ['13.0000', '109.0000'], 'QD-MUG-STD' => ['8.0000', '48.0000'], 'QD-TRAY-STD' => ['9.0000', '45.0000']] as $sku => [$quantity, $value]) {
        $level = InventoryLevel::query()->whereHas('variant', fn ($query) => $query->where('sku', $sku))->firstOrFail();
        expect($level->quantity)->toBe($quantity)->and($level->valuation_value)->toBe($value);
    }
    expect(OpenItem::query()->where('source_type', (new SalesInvoice)->getMorphClass())
        ->where('source_id', $delivered->salesInvoice->id)->value('outstanding_amount'))->toBe('0.0000');
    expect(DeliveryCompanyCollection::query()->firstOrFail()->normalized_amount)->toBe('12.0000')
        ->and(DeliveryCompanyCollection::query()->firstOrFail()->companyOpenItem->outstanding_amount)->toBe('6.0000');
    $sypPurchase = PurchaseInvoice::query()->where('supplier_invoice_number', 'QD-PI-2')->firstOrFail();
    expect(OpenItem::query()->where('source_type', $sypPurchase->getMorphClass())
        ->where('source_id', $sypPurchase->id)->value('outstanding_amount'))->toBe('48000.0000');
    expect(JournalEntry::query()->where('source_type', $sypPurchase->getMorphClass())
        ->where('source_id', $sypPurchase->id)->firstOrFail()->lines()
        ->where('exchange_rate_snapshot', '0.001000000000')->exists())->toBeTrue();
    foreach (JournalEntry::query()->with('lines')->get() as $entry) {
        expect($entry->lines->reduce(fn (string $sum, $line): string => bcadd($sum, (string) $line->debit, 4), '0.0000'))
            ->toBe($entry->lines->reduce(fn (string $sum, $line): string => bcadd($sum, (string) $line->credit, 4), '0.0000'));
    }
    $trial = app(AccountingReportService::class)->trialBalance(today()->startOfYear()->toDateString(), today()->toDateString(), 'USD');
    expect(app(AccountingReportService::class)->balanceSheet(today()->toDateString(), 'USD', $trial)['difference'])->toBe('0.0000');
    expect(app(AccountingReportService::class)->incomeStatement($trial)['net_income'])->toBe('43.0000');

    $actor = User::query()->where('email', 'quick-demo-admin@example.test')->firstOrFail();
    $invoice = SalesInvoice::query()->where('notes', 'KOKILO-QUICK-DEMO-SALE-1')->firstOrFail();
    $this->actingAs($actor)->get(route('admin.sales.thermal-print', $invoice))->assertOk()->assertSee('window.print()');
    $this->get(route('admin.purchases.thermal-print', PurchaseInvoice::query()->where('supplier_invoice_number', 'QD-PI-2')->firstOrFail()))
        ->assertOk()->assertSee('window.print()');
    $this->get(route('admin.orders.labels', ['selected_ids' => [$delivered->id]]))->assertOk()->assertSee('window.print()');

    $before = [JournalEntry::query()->count(), TreasuryMovement::query()->count(), Payment::query()->count(),
        PurchaseInvoice::query()->count(), Order::query()->count(), SalesInvoice::query()->count()];
    app(QuickDemoSeeder::class)->run();
    expect([JournalEntry::query()->count(), TreasuryMovement::query()->count(), Payment::query()->count(),
        PurchaseInvoice::query()->count(), Order::query()->count(), SalesInvoice::query()->count()])->toBe($before);
    expect(DB::table('jobs')->where('payload', 'like', '%SendTelegramMessage%')->count())->toBe(0);
});
