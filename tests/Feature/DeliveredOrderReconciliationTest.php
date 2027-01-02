<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\AuditLog;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Services\DeliveredOrderReconciliationService;
use App\Services\InvoiceCreationService;
use App\Services\PaymentService;
use App\Services\SalesInvoiceService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AutomaticCollectionFixture;

test('historical dry run classifies missing invoice without posting or collecting', function () {
    [$order] = AutomaticCollectionFixture::create();
    $order->update(['status' => OrderStatus::Delivered, 'fulfilled_at' => now()->subDays(3)]);
    $before = [SalesInvoice::query()->count(), Payment::query()->count(), JournalEntry::query()->count(), StockMovement::query()->count(), AuditLog::query()->count()];
    $this->artisan('orders:reconcile-delivered', ['--dry-run' => true, '--order' => [$order->id]])->assertSuccessful();
    $report = app(DeliveredOrderReconciliationService::class)->inspect($order->fresh());
    expect($report['categories'])->toContain('A', 'H')->and($report['outstanding_normalized'])->toBeNull()
        ->and([SalesInvoice::query()->count(), Payment::query()->count(), JournalEntry::query()->count(), StockMovement::query()->count(), AuditLog::query()->count()])->toBe($before);
});

test('verified partial historical collection is settled once and preserves invoice and inventory', function () {
    [$order, $actor, $accounts] = AutomaticCollectionFixture::create();
    $deliveredAt = now()->startOfSecond();
    $order->update(['status' => OrderStatus::Delivered, 'fulfilled_at' => $deliveredAt]);
    $invoice = app(InvoiceCreationService::class)->createFromDeliveredOrder($order, $actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    app(PaymentService::class)->registerInvoicePayment($invoice->fresh(), $accounts['usd_cash'], '5.0000', PaymentMethod::Cash,
        $actor, now()->toDateTimeString(), (string) Str::uuid());
    $evidence = ['order_id' => $order->id, 'reference' => 'Actual verified receipt 123', 'amount' => '15.0000', 'currency' => 'USD',
        'collected_at' => now()->toDateTimeString(), 'method' => 'cash', 'treasury_id' => $accounts['usd_cash']->id, 'custody' => false];
    $beforeStock = StockMovement::query()->count();
    $service = app(DeliveredOrderReconciliationService::class);
    $result = $service->apply($order, $evidence, $actor, (string) Str::uuid());
    expect($result['result'])->toBe('reconciled')->and($invoice->fresh()->paid_total)->toBe('20.0000')
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($order->fresh()->fulfilled_at->toDateTimeString())->toBe($deliveredAt->toDateTimeString())
        ->and(StockMovement::query()->count())->toBe($beforeStock)->and($accounts['usd_cash']->fresh()->balance)->toBe('20.0000');
    $counts = [Payment::query()->count(), JournalEntry::query()->count(), AuditLog::query()->count()];
    expect($service->apply($order, $evidence, $actor, (string) Str::uuid())['result'])->toBe('already_processed')
        ->and([Payment::query()->count(), JournalEntry::query()->count(), AuditLog::query()->count()])->toBe($counts);
    $evidence['reference'] = 'Different actual receipt';
    expect(fn () => $service->apply($order, $evidence, $actor, (string) Str::uuid()))->toThrow(DomainException::class, 'بإثبات مختلف');
});

test('historical apply rejects missing evidence or earlier stock deduction without changing balances', function () {
    [$order, $actor, $accounts, $level] = AutomaticCollectionFixture::create();
    $order->update(['status' => OrderStatus::Delivered, 'fulfilled_at' => now()->subDay()]);
    $evidence = ['order_id' => $order->id, 'reference' => 'Verified historical evidence', 'amount' => '20.0000', 'currency' => 'USD',
        'collected_at' => now()->toDateTimeString(), 'method' => 'cash', 'treasury_id' => $accounts['usd_cash']->id, 'custody' => false];
    expect(fn () => app(DeliveredOrderReconciliationService::class)->apply($order, $evidence, $actor, (string) Str::uuid()))->toThrow(DomainException::class, 'مراجعة تاريخية للمخزون');
    $this->artisan('orders:reconcile-delivered', ['--apply' => true])->assertFailed();
    expect(SalesInvoice::query()->count())->toBe(0)->and(Payment::query()->count())->toBe(0)
        ->and($accounts['usd_cash']->fresh()->balance)->toBe('0.0000')->and($level->fresh()->quantity)->toBe('10.0000');
});

test('same-day missing invoice can be reconciled only through an authorized explicit evidence batch', function () {
    [$order, $actor, $accounts] = AutomaticCollectionFixture::create();
    $order->update(['status' => OrderStatus::Delivered, 'fulfilled_at' => now()]);
    $path = 'reconciliation/evidence-'.Str::uuid().'.json';
    Storage::disk('local')->put($path, json_encode([['order_id' => $order->id, 'reference' => 'Verified cashier evidence', 'amount' => '20.0000', 'currency' => 'USD',
        'collected_at' => now()->toDateTimeString(), 'method' => 'cash', 'treasury_id' => $accounts['usd_cash']->id, 'custody' => false]]));
    try {
        $this->artisan('orders:reconcile-delivered', ['--apply' => true, '--confirm-collections' => true, '--batch' => (string) Str::uuid(),
            '--actor' => $actor->id, '--evidence' => Storage::disk('local')->path($path)])->assertSuccessful();
        expect($order->salesInvoice()->firstOrFail()->paid_total)->toBe('20.0000');
    } finally {
        Storage::disk('local')->delete($path);
    }
});
