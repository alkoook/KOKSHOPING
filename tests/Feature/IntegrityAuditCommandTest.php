<?php

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\DocumentStatus;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\OpenItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TreasuryAccountType;
use App\Models\Account;
use App\Models\Customer;
use App\Models\InventoryCostLayer;
use App\Models\InventoryLevel;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditService;
use App\Services\PaymentService;
use App\Services\StorefrontPaymentService;
use App\Services\StorefrontSettings;
use App\Services\TreasuryService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\Support\PaymentIntegrationTestContext;

test('integrity audit is read only and reports no confirmed discrepancies for empty configured books', function () {
    $actor = User::factory()->create();
    PaymentIntegrationTestContext::configure($actor);
    foreach (['reports.view', 'audit.view'] as $name) {
        Permission::findOrCreate($name, 'web');
        $actor->givePermissionTo($name);
    }
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop|truncate)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });
    Notification::fake();
    Artisan::call('kokilo:audit-integrity', ['--actor' => $actor->id, '--json' => true]);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['confirmed_count'])->toBe(0)->and($report['read_only'])->toBeTrue()->and($writes)->toBe([]);
    Notification::assertNothingSent();
});

test('integrity audit detects synthetic inventory and treasury discrepancies without changing them or exposing personal data', function () {
    $actor = User::factory()->create();
    $accounts = PaymentIntegrationTestContext::configure($actor);
    foreach (['reports.view', 'audit.view'] as $name) {
        Permission::findOrCreate($name, 'web');
        $actor->givePermissionTo($name);
    }
    $level = InventoryLevel::query()->create(['warehouse_id' => Warehouse::factory()->create()->id,
        'product_variant_id' => ProductVariant::factory()->create()->id, 'quantity' => '2.0000', 'reserved_quantity' => '3.0000']);
    $accounts['usd_cash']->update(['balance' => '10.0000']);
    $exit = Artisan::call('kokilo:audit-integrity', ['--actor' => $actor->id, '--json' => true, '--limit' => 1]);
    $output = Artisan::output();
    $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    $checks = collect($report['findings'])->pluck('check');
    expect($exit)->toBe(1)->and($report['confirmed_count'])->toBeGreaterThanOrEqual(2)->and($report['details_truncated'])->toBeTrue()
        ->and($checks)->toContain('مخزون متاح سالب')
        ->and($output)->not->toContain($actor->email)->and($level->fresh()->reserved_quantity)->toBe('3.0000')
        ->and($accounts['usd_cash']->fresh()->balance)->toBe('10.0000');
});

test('integrity audit requires explicit authorized active actor', function () {
    $actor = User::factory()->create();
    $this->artisan('kokilo:audit-integrity', ['--actor' => $actor->id])->assertFailed();
});

test('integrity audit detects the same legacy ShamCash reference across different treasuries for one receiving destination', function () {
    $actor = User::factory()->create();
    $accounts = PaymentIntegrationTestContext::configure($actor);
    $accounts['usd_cash']->update(['type' => TreasuryAccountType::Wallet]);
    $secondLedger = Account::query()->create([
        'code' => 'AUD-1102',
        'name' => 'Audit second USD wallet',
        'type' => AccountType::Asset,
        'normal_balance' => NormalBalance::Debit,
        'is_active' => true,
        'allows_posting' => false,
        'is_control_account' => true,
    ]);
    $secondTreasury = app(TreasuryService::class)->createAccount(
        'Audit second USD wallet', TreasuryAccountType::Wallet, FundOwnership::Platform, 'USD', $secondLedger, $actor,
    );
    foreach (['reports.view', 'audit.view'] as $name) {
        Permission::findOrCreate($name, 'web');
        $actor->givePermissionTo($name);
    }
    app(StorefrontSettings::class)->update([
        'storefront.sham_cash_destination' => 'SYNTHETIC-SHARED-DESTINATION',
    ], app(AuditService::class), $actor);
    $reference = 'SCOPE-SHARED-204';
    $treasuries = [$accounts['usd_cash'], $secondTreasury];
    $settlementTreasuryIds = [];

    foreach ($treasuries as $index => $treasury) {
        $customer = Customer::factory()->create();
        $order = Order::factory()->create(['customer_id' => $customer->id]);
        $idempotencyKey = (string) Str::uuid();
        PaymentAttempt::factory()->create([
            'order_id' => $order->id,
            'status' => PaymentAttemptStatus::Verified,
            'reference' => $index === 0 ? "  {$reference}  " : $reference,
            'idempotency_key' => $idempotencyKey,
            'verified_by' => $actor->id,
            'verified_at' => now(),
        ]);
        app(PaymentService::class)->recordAdvance(
            $customer, $treasury, '1.0000', PaymentMethod::ShamCash, $actor, '2026-12-30', $idempotencyKey, null, $reference,
        );
        $settlementTreasuryIds[] = DB::table('settlement_payments')->where('idempotency_key', $idempotencyKey)->value('treasury_account_id');
    }

    $exit = Artisan::call('kokilo:audit-integrity', ['--actor' => $actor->id, '--json' => true]);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $duplicate = collect($report['findings'])->firstWhere('check', 'مراجع ShamCash تاريخية غير محددة الوجهة');

    expect(count(array_unique($settlementTreasuryIds)))->toBe(2)
        ->and($exit)->toBe(0)
        ->and($duplicate)->not->toBeNull()
        ->and($duplicate['difference'])->toBe('1.0000')
        ->and($duplicate['classification'])->toBe('review');
});

test('integrity audit keeps the same ShamCash reference valid for distinct receiving destinations', function () {
    $actor = User::factory()->create();
    $accounts = PaymentIntegrationTestContext::configure($actor);
    foreach (['reports.view', 'audit.view'] as $name) {
        Permission::findOrCreate($name, 'web');
        $actor->givePermissionTo($name);
    }
    $reference = 'SCOPE-DESTINATIONS-205';
    $scopeA = StorefrontPaymentService::receivingDestinationScope('SYNTHETIC-DESTINATION-A');
    $scopeB = StorefrontPaymentService::receivingDestinationScope(' SYNTHETIC-DESTINATION-B ');
    $attempts = [];

    foreach ([$scopeA, $scopeB] as $scope) {
        $attempt = PaymentAttempt::factory()->create([
            'status' => PaymentAttemptStatus::Verified,
            'reference' => " {$reference} ",
            'verified_by' => $actor->id,
            'verified_at' => now(),
        ]);
        DB::table('verified_external_payment_references')->insert([
            'provider' => 'sham_cash',
            'account_scope' => $scope,
            'normalized_reference' => StorefrontPaymentService::normalizedReference($attempt->reference),
            'payment_attempt_id' => $attempt->id,
            'treasury_account_id' => $accounts['usd_cash']->id,
            'created_at' => now(),
        ]);
        $attempts[] = $attempt;
    }

    $exit = Artisan::call('kokilo:audit-integrity', ['--actor' => $actor->id, '--json' => true]);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $duplicateClaims = collect($report['findings'])->where('check', 'مرجع تحويل معتمد مكرر');
    $legacyDuplicates = collect($report['findings'])->where('check', 'مراجع ShamCash تاريخية غير محددة الوجهة');

    expect($scopeA)->not->toBe($scopeB)
        ->and($exit)->toBe(0)
        ->and($duplicateClaims)->toBeEmpty()
        ->and($legacyDuplicates)->toBeEmpty()
        ->and(count($attempts))->toBe(2);
});

test('integrity audit reports inventory, journal, treasury and control-account discrepancies without writing or exposing customer data', function () {
    $actor = User::factory()->create();
    $accounts = PaymentIntegrationTestContext::configure($actor);
    foreach (['reports.view', 'audit.view'] as $name) {
        Permission::findOrCreate($name, 'web');
        $actor->givePermissionTo($name);
    }
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    $valuedLevel = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '5.0000',
        'reserved_quantity' => '1.0000',
        'valuation_quantity' => '4.0000',
        'valuation_value' => '9.0000',
        'valuation_currency_code' => 'USD',
    ]);
    InventoryCostLayer::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'original_quantity' => '5.0000',
        'remaining_quantity' => '3.0000',
        'original_functional_value' => '12.0000',
        'remaining_functional_value' => '7.0000',
        'original_unit_cost' => '2.4000',
        'transaction_currency_code' => 'USD',
        'functional_currency_code' => 'USD',
        'received_at' => now(),
    ]);
    $unvaluedLevel = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => ProductVariant::factory()->create()->id,
        'quantity' => '3.0000',
        'reserved_quantity' => '0.0000',
    ]);
    $orphanVariant = ProductVariant::factory()->create();
    $orphanLevel = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $orphanVariant->id,
        'quantity' => '2.0000',
        'reserved_quantity' => '1.0000',
    ]);
    DB::table('product_variants')->where('id', $orphanVariant->id)->update(['deleted_at' => now()]);
    $periodId = DB::table('financial_periods')->value('id');
    $journalId = DB::table('journal_entries')->insertGetId([
        'entry_number' => 'AUDIT-UNBALANCED-'.Str::uuid(),
        'financial_period_id' => $periodId,
        'entry_date' => today()->toDateString(),
        'status' => 'posted',
        'posting_type' => 'audit.synthetic',
        'source_type' => 'audit.synthetic',
        'source_id' => 930001,
        'idempotency_key' => Str::uuid(),
        'description' => 'Synthetic audit diagnostic fixture',
        'posted_by' => $actor->id,
        'posted_at' => now(),
        'functional_currency_code' => 'USD',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('journal_entry_lines')->insert([
        ['journal_entry_id' => $journalId, 'account_id' => $accounts['capital']->id, 'debit' => '10.0000', 'credit' => '0.0000', 'created_at' => now(), 'updated_at' => now()],
        ['journal_entry_id' => $journalId, 'account_id' => $accounts['usd_cash']->ledger_account_id, 'debit' => '0.0000', 'credit' => '9.0000', 'created_at' => now(), 'updated_at' => now()],
    ]);
    $accounts['usd_cash']->update(['balance' => '4.0000', 'functional_balance' => '3.0000']);
    $controlPurpose = collect(ControlAccountPurpose::cases())->first(fn (ControlAccountPurpose $purpose): bool => ! DB::table('accounting_control_accounts')->where('purpose', $purpose->value)->exists());
    $financialPurpose = collect(FinancialAccountPurpose::cases())->first(fn (FinancialAccountPurpose $purpose): bool => ! DB::table('accounting_account_mappings')->where('purpose', $purpose->value)->exists());
    expect($controlPurpose)->not->toBeNull()->and($financialPurpose)->not->toBeNull();
    DB::table('accounting_control_accounts')->insert([
        'purpose' => $controlPurpose->value, 'account_id' => $accounts['usd_cash']->ledger_account_id,
        'configured_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('accounting_account_mappings')->insert([
        'purpose' => $financialPurpose->value, 'account_id' => $accounts['usd_cash']->ledger_account_id,
        'configured_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $before = [
        'inventory' => DB::table('inventory_levels')->whereIn('id', [$valuedLevel->id, $unvaluedLevel->id, $orphanLevel->id])->orderBy('id')->get()->toArray(),
        'treasury' => DB::table('treasury_accounts')->where('id', $accounts['usd_cash']->id)->first(),
        'journal' => DB::table('journal_entries')->where('id', $journalId)->first(),
    ];
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop|truncate)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });
    Notification::fake();

    $exit = Artisan::call('kokilo:audit-integrity', ['--actor' => $actor->id, '--json' => true]);
    $output = Artisan::output();
    $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    $checks = collect($report['findings'])->keyBy('check');
    $after = [
        'inventory' => DB::table('inventory_levels')->whereIn('id', [$valuedLevel->id, $unvaluedLevel->id, $orphanLevel->id])->orderBy('id')->get()->toArray(),
        'treasury' => DB::table('treasury_accounts')->where('id', $accounts['usd_cash']->id)->first(),
        'journal' => DB::table('journal_entries')->where('id', $journalId)->first(),
    ];

    expect($exit)->toBe(1)
        ->and($report['read_only'])->toBeTrue()
        ->and($checks->has('كمية طبقات FIFO'))->toBeTrue()
        ->and($checks->get('كمية طبقات FIFO')['classification'])->toBe('confirmed')
        ->and($checks->has('قيمة طبقات FIFO'))->toBeTrue()
        ->and($checks->has('قيمة المخزون والأستاذ'))->toBeTrue()
        ->and($checks->has('قيد غير متوازن'))->toBeTrue()
        ->and($checks->has('رصيد الخزينة والحركات'))->toBeTrue()
        ->and($checks->has('رصيد الخزينة الوظيفي والأستاذ'))->toBeTrue()
        ->and($checks->has('خزينة مرتبطة بحساب رقابي آخر'))->toBeTrue()
        ->and($checks->has('خزينة مرتبطة بغرض مالي'))->toBeTrue()
        ->and($checks->has('مخزون غير مقوم'))->toBeTrue()
        ->and($checks->get('مخزون غير مقوم')['classification'])->toBe('review')
        ->and($checks->has('مطابقة الحجز والطلبات'))->toBeTrue()
        ->and($checks->get('مطابقة الحجز والطلبات')['classification'])->toBe('review')
        ->and($checks->has('مرجع حجز محذوف'))->toBeTrue()
        ->and($output)->not->toContain('customer-private@example.test')
        ->and($writes)->toBe([])
        ->and($after)->toEqual($before);
    Notification::assertNothingSent();
});

test('integrity audit reports payment, invoice and delivery discrepancies with review cases separated', function () {
    $actor = User::factory()->create();
    $accounts = PaymentIntegrationTestContext::configure($actor);
    foreach (['reports.view', 'audit.view'] as $name) {
        Permission::findOrCreate($name, 'web');
        $actor->givePermissionTo($name);
    }
    $customer = Customer::factory()->create(['email' => 'customer-private@example.test']);
    $base = [
        'party_type' => $customer->getMorphClass(), 'party_id' => $customer->id,
        'currency_code' => 'USD', 'original_amount' => '10.0000', 'normalized_amount' => '10.0000',
        'functional_amount' => '10.0000', 'outstanding_amount' => '12.0000', 'outstanding_functional_amount' => '12.0000',
        'idempotency_key' => Str::uuid(), 'recognized_on' => today()->toDateString(), 'status' => 'posted',
        'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
    ];
    $openItem = OpenItem::query()->create($base + [
        'item_number' => 'AUDIT-OPEN-ITEM-'.Str::uuid(), 'type' => OpenItemType::Receivable,
    ]);
    $settlementId = DB::table('settlement_payments')->insertGetId([
        'payment_number' => 'AUDIT-REFUND-SETTLEMENT-'.Str::uuid(), 'direction' => 'receipt',
        'party_type' => $customer->getMorphClass(), 'party_id' => $customer->id,
        'treasury_account_id' => $accounts['usd_cash']->id, 'fund_ownership' => 'platform', 'currency_code' => 'USD',
        'original_amount' => '8.0000', 'normalized_amount' => '8.0000', 'functional_amount' => '8.0000',
        'unapplied_amount' => '8.0000', 'unapplied_functional_amount' => '8.0000', 'idempotency_key' => Str::uuid(),
        'paid_on' => today()->toDateString(), 'status' => 'posted', 'created_by' => $actor->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('payments')->insert([
        'payable_type' => $customer->getMorphClass(), 'payable_id' => $customer->id,
        'payment_number' => 'AUDIT-REFUND-'.Str::uuid(), 'direction' => 'outgoing', 'method' => 'sham_cash',
        'status' => 'completed', 'currency' => 'USD', 'amount' => '8.0000', 'idempotency_key' => Str::uuid(),
        'refunded_settlement_payment_id' => $settlementId, 'paid_at' => now(), 'created_by' => $actor->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $historicalRefundOrder = Order::factory()->create(['payment_status' => PaymentStatus::Refunded]);
    DB::table('payments')->insert([
        'payable_type' => $historicalRefundOrder->getMorphClass(), 'payable_id' => $historicalRefundOrder->id,
        'payment_number' => 'AUDIT-OLD-REFUND-'.Str::uuid(), 'direction' => 'outgoing', 'method' => 'sham_cash',
        'status' => 'completed', 'currency' => 'USD', 'amount' => '2.0000', 'idempotency_key' => Str::uuid(),
        'paid_at' => now(), 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $invoiceWithoutItem = SalesInvoice::factory()->create([
        'customer_id' => $customer->id, 'status' => DocumentStatus::Posted, 'posted_by' => $actor->id, 'posted_at' => now(),
        'grand_total' => '10.0000', 'payment_status' => PaymentStatus::Unpaid,
    ]);
    $mismatchOrder = Order::factory()->create(['customer_id' => $customer->id, 'payment_status' => PaymentStatus::Unpaid]);
    $mismatchInvoice = SalesInvoice::factory()->create([
        'order_id' => $mismatchOrder->id, 'customer_id' => $customer->id, 'status' => DocumentStatus::Posted,
        'posted_by' => $actor->id, 'posted_at' => now(), 'grand_total' => '10.0000', 'paid_total' => '5.0000',
        'payment_status' => PaymentStatus::PartiallyPaid,
    ]);
    OpenItem::query()->create([
        'item_number' => 'AUDIT-INVOICE-ITEM-'.Str::uuid(), 'type' => OpenItemType::Receivable,
        'party_type' => $customer->getMorphClass(), 'party_id' => $customer->id,
        'source_type' => $mismatchInvoice->getMorphClass(), 'source_id' => $mismatchInvoice->id,
        'currency_code' => 'USD', 'original_amount' => '10.0000', 'normalized_amount' => '10.0000',
        'functional_amount' => '10.0000', 'outstanding_amount' => '4.0000', 'outstanding_functional_amount' => '4.0000',
        'idempotency_key' => Str::uuid(), 'recognized_on' => today()->toDateString(), 'status' => 'posted',
        'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $deliveredWithoutInvoice = Order::factory()->create(['status' => OrderStatus::Delivered]);
    $duplicateOrder = Order::factory()->create(['customer_id' => $customer->id]);
    $uniqueInvoice = SalesInvoice::factory()->create(['order_id' => $duplicateOrder->id, 'customer_id' => $customer->id]);
    expect(fn () => SalesInvoice::factory()->create(['order_id' => $duplicateOrder->id, 'customer_id' => $customer->id]))
        ->toThrow(QueryException::class);
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop|truncate)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });
    Notification::fake();

    $exit = Artisan::call('kokilo:audit-integrity', ['--actor' => $actor->id, '--json' => true]);
    $output = Artisan::output();
    $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    $checks = collect($report['findings'])->keyBy('check');

    expect($exit)->toBe(1)
        ->and($checks->has('ذمة سالبة أو تتجاوز أصلها'))->toBeTrue()
        ->and($checks->has('مقدم مرتجع قابل للتخصيص'))->toBeTrue()
        ->and($checks->get('مقدم مرتجع قابل للتخصيص')['classification'])->toBe('confirmed')
        ->and($checks->has('استرداد مقدم تاريخي دون ربط'))->toBeTrue()
        ->and($checks->get('استرداد مقدم تاريخي دون ربط')['classification'])->toBe('review')
        ->and($checks->has('فاتورة دون ذمة موثقة'))->toBeTrue()
        ->and($checks->get('فاتورة دون ذمة موثقة')['classification'])->toBe('review')
        ->and($checks->has('إسقاط الفاتورة والذمة'))->toBeTrue()
        ->and($checks->has('مقبوض الفاتورة والتخصيصات'))->toBeTrue()
        ->and($checks->has('طلب مسلم دون فاتورة مرحلة'))->toBeTrue()
        ->and($checks->has('حالة دفع الطلب والفاتورة'))->toBeTrue()
        ->and($checks->has('أكثر من فاتورة للطلب'))->toBeFalse()
        ->and($uniqueInvoice->exists)->toBeTrue()
        ->and($deliveredWithoutInvoice->exists)->toBeTrue()
        ->and($openItem->fresh()->outstanding_amount)->toBe('12.0000')
        ->and($output)->not->toContain($customer->email)
        ->and($writes)->toBe([]);
    Notification::assertNothingSent();
});
