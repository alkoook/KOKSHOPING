<?php

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\DocumentStatus;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\TreasuryAccountType;
use App\Models\Account;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\Supplier;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingControlAccountService;
use App\Services\AuditService;
use App\Services\InventoryService;
use App\Services\InvoiceCreationService;
use App\Services\OrderService;
use App\Services\PurchaseInvoiceService;
use App\Services\SalesInvoiceService;
use App\Services\StorefrontAdvanceRefundService;
use App\Services\StorefrontPaymentService;
use App\Services\StorefrontSettings;
use App\Services\TreasuryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Process\Process;
use Tests\Support\PaymentIntegrationTestContext;
use Tests\TestCase;

uses(TestCase::class);

function stabilizationRace(array $jobs): array
{
    $directory = sys_get_temp_dir().'/kokilo-race-'.bin2hex(random_bytes(6));
    mkdir($directory);
    $release = $directory.'/release';
    $processes = [];
    foreach ($jobs as $index => $job) {
        $process = new Process([PHP_BINARY, base_path('tests/Support/financial-concurrency-worker.php'), json_encode($job + ['barrier' => $directory.'/'.$index, 'release' => $release], JSON_THROW_ON_ERROR)], base_path());
        $process->setTimeout(45)->start();
        $processes[] = $process;
    }
    try {
        $deadline = microtime(true) + 30;
        while (count(glob($directory.'/*.ready')) < count($jobs)) {
            foreach ($processes as $process) {
                if (! $process->isRunning()) {
                    throw new RuntimeException('Concurrency worker failed: '.$process->getErrorOutput());
                }
            }
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Workers did not reach the shared barrier.');
            }
            usleep(10000);
        }
        touch($release);
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
            $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }
        expect(count(array_unique(array_column($results, 'connection'))))->toBe(count($jobs));

        return $results;
    } finally {
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        foreach (glob($directory.'/*') as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
}

test('independent MariaDB processes serialize stock sales reservations fulfillment and verified transfers', function () {
    $settings = json_decode(file_get_contents(sys_get_temp_dir().'/kokilo-phase1-concurrency.json'), true, flags: JSON_THROW_ON_ERROR);
    expect($settings['db'])->toMatch('/^kokilo_final_test_[a-f0-9]{8}$/');
    $previousEnvironment = [];
    foreach (['DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $name) {
        $previousEnvironment[$name] = getenv($name);
    }
    $this->beforeApplicationDestroyed(function () use ($previousEnvironment): void {
        foreach ($previousEnvironment as $name => $value) {
            if ($value === false) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                putenv($name.'='.$value);
                $_ENV[$name] = $_SERVER[$name] = $value;
            }
        }
    });
    foreach (['DB_DATABASE' => $settings['db'], 'DB_USERNAME' => $settings['user'], 'DB_PASSWORD' => $settings['password']] as $name => $value) {
        putenv($name.'='.$value);
        $_ENV[$name] = $_SERVER[$name] = $value;
    }
    config(['database.connections.mysql.database' => $settings['db'], 'database.connections.mysql.username' => $settings['user'], 'database.connections.mysql.password' => $settings['password']]);
    DB::purge('mysql');
    $db = DB::connection();
    expect($db->selectOne('SELECT DATABASE() selected_database')->selected_database)->toBe($settings['db']);
    foreach ([['sale', '2.0000', 'sale', '2.0000', '8.0000'], ['reserve', '8.0000', 'sale', '3.0000', '0.0000'], ['commit', '8.0000', 'sale', '2.0000', '8.0000']] as [$first, $firstQty, $second, $secondQty, $reserved]) {
        $warehouse = Warehouse::factory()->create();
        $variant = ProductVariant::factory()->create(['track_inventory' => true]);
        $level = InventoryLevel::create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '10.0000', 'reserved_quantity' => $reserved]);
        $order = Order::factory()->create();
        $common = ['variant' => $variant->id, 'warehouse' => $warehouse->id, 'order' => $order->id];
        $results = stabilizationRace([
            $common + ['mode' => $first, 'quantity' => $firstQty, 'key' => (string) Str::uuid()],
            $common + ['mode' => $second, 'quantity' => $secondQty, 'key' => (string) Str::uuid()],
        ]);
        expect(collect($results)->where('outcome', 'accepted')->count())->toBe($first === 'commit' ? 2 : 1);
        expect(bccomp($level->fresh()->quantity, $level->fresh()->reserved_quantity, 4))->toBeGreaterThanOrEqual(0);
        if ($first === 'commit') {
            expect($level->fresh()->quantity)->toBe('0.0000')->and($level->fresh()->reserved_quantity)->toBe('0.0000');
        }
    }
    $actor = User::query()->first();
    if (TreasuryAccount::query()->count() === 0) {
        $actor ??= User::factory()->create();
        $accounts = PaymentIntegrationTestContext::configure($actor);
        $wallet = $accounts['usd_cash'];
        $wallet->update(['type' => TreasuryAccountType::Wallet]);
        foreach (['orders.update'] as $name) {
            Permission::findOrCreate($name, 'web');
            $actor->givePermissionTo($name);
        }
        app(StorefrontSettings::class)->update(['storefront.sham_cash_destination' => 'SYNTHETIC-CONCURRENCY-ACCOUNT',
            'storefront.sham_cash_treasury_account_id_usd' => (string) $wallet->id,
            'storefront.customer_advances_account_id' => (string) app(AccountingControlAccountService::class)->account(ControlAccountPurpose::CustomerAdvances)->id], app(AuditService::class), $actor);
    }
    $wallet = TreasuryAccount::query()->where('currency_code', 'USD')->firstOrFail();
    $before = $wallet->balance;
    $reference = 'RACE-'.Str::uuid();
    $first = PaymentAttempt::factory()->create(['reference' => $reference]);
    $second = PaymentAttempt::factory()->create(['reference' => $reference]);
    $results = stabilizationRace([['mode' => 'verify', 'attempt' => $first->id, 'actor' => $actor->id], ['mode' => 'verify', 'attempt' => $second->id, 'actor' => $actor->id]]);
    expect(collect($results)->where('outcome', 'accepted')->count())->toBe(1);
    expect($wallet->fresh()->balance)->toBe(bcadd($before, '20.0000', 4));
    $approved = PaymentAttempt::query()->whereIn('id', [$first->id, $second->id])->where('status', 'verified')->firstOrFail();
    $approved->order->update(['payment_method' => PaymentMethod::ShamCash]);
    app(OrderService::class)->transition($approved->order, OrderStatus::Cancelled, $actor);
    $results = stabilizationRace(array_fill(0, 2, ['mode' => 'refund', 'order' => $approved->order_id, 'actor' => $actor->id, 'reference' => 'REFUND-'.$reference]));
    expect(array_column($results, 'outcome'))->toBe(['accepted', 'accepted'])->and($results[0]['id'])->toBe($results[1]['id']);
    expect($wallet->fresh()->balance)->toBe($before);

    $ledger = Account::query()->create(['code' => 'RACE-'.bin2hex(random_bytes(5)), 'name' => 'Synthetic race cash', 'type' => AccountType::Asset,
        'normal_balance' => NormalBalance::Debit, 'is_active' => true, 'is_control_account' => true, 'allows_posting' => false]);
    $cash = app(TreasuryService::class)->createAccount('Synthetic race cash '.bin2hex(random_bytes(3)), TreasuryAccountType::Cashbox, FundOwnership::Platform, 'USD', $ledger, $actor);
    app(StorefrontSettings::class)->update(['orders.collection.treasury_usd' => (string) $cash->id, 'orders.collection.method' => 'cash'], app(AuditService::class), $actor);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['track_inventory' => true]);
    $variant->product->update(['track_inventory' => true]);
    $purchase = app(InvoiceCreationService::class)->createPurchase(Supplier::factory()->create(), $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '10.0000', 'unit_cost' => '6.0000']], $actor);
    app(PurchaseInvoiceService::class)->post($purchase, $actor, true);
    app(InventoryService::class)->reserve($variant, $warehouse, '8.0000');
    $customer = Customer::factory()->create();
    $drafts = [];
    foreach ([1, 2] as $index) {
        $drafts[] = app(InvoiceCreationService::class)->createSale($customer, $warehouse, today()->toDateString(), 'USD',
            [['variant_id' => $variant->id, 'quantity' => '2.0000', 'unit_price' => '20.0000']], $actor);
    }
    $results = stabilizationRace(array_map(fn ($invoice): array => ['mode' => 'post_invoice', 'invoice' => $invoice->id, 'actor' => $actor->id], $drafts));
    expect(collect($results)->where('outcome', 'accepted')->count())->toBe(1);
    $sale = SalesInvoice::findOrFail(collect($results)->firstWhere('outcome', 'accepted')['id']);
    $level = InventoryLevel::query()->where('warehouse_id', $warehouse->id)->where('product_variant_id', $variant->id)->firstOrFail();
    expect($level->quantity)->toBe('8.0000')->and($level->reserved_quantity)->toBe('8.0000')->and($level->valuation_value)->toBe('48.0000');
    $order = Order::factory()->create(['customer_id' => $customer->id, 'source_warehouse_id' => $warehouse->id,
        'status' => OrderStatus::Shipped, 'currency' => 'USD', 'subtotal' => '160.0000', 'grand_total' => '160.0000', 'payment_method' => PaymentMethod::CashOnDelivery]);
    $order->items()->create(['product_variant_id' => $variant->id, 'product_name' => $variant->product->name, 'sku' => $variant->sku, 'quantity' => '8.0000', 'unit_price' => '20.0000', 'line_total' => '160.0000']);
    $delivery = ['mode' => 'deliver', 'order' => $order->id, 'actor' => $actor->id];
    $results = stabilizationRace([$delivery, $delivery]);
    expect(array_column($results, 'outcome'))->toBe(['accepted', 'accepted']);
    expect($order->salesInvoice()->count())->toBe(1)->and($order->salesInvoice()->firstOrFail()->payments()->count())->toBe(1)
        ->and($level->fresh()->quantity)->toBe('0.0000')->and($level->fresh()->reserved_quantity)->toBe('0.0000')
        ->and($level->fresh()->valuation_value)->toBe('0.0000')->and($cash->fresh()->balance)->toBe('160.0000');
    $payment = ['mode' => 'pay_invoice', 'invoice' => $sale->id, 'treasury' => $cash->id, 'amount' => '40.0000', 'actor' => $actor->id, 'paid_at' => now()->toDateTimeString(), 'key' => (string) Str::uuid()];
    $different = $payment;
    $different['key'] = (string) Str::uuid();
    $results = stabilizationRace([$payment, $different]);
    expect(collect($results)->where('outcome', 'accepted')->count())->toBe(1);
    $payment['key'] = Payment::findOrFail(collect($results)->firstWhere('outcome', 'accepted')['id'])->idempotency_key;
    $results = stabilizationRace([$payment, $payment]);
    expect(array_column($results, 'outcome'))->toBe(['accepted', 'accepted'])->and($results[0]['id'])->toBe($results[1]['id']);
    expect($sale->payments()->count())->toBe(1)->and($sale->fresh()->paid_total)->toBe('40.0000')->and($cash->fresh()->balance)->toBe('200.0000');
    $inventoryAccount = app(AccountingControlAccountService::class)->account(ControlAccountPurpose::InventoryAsset);
    $inventoryBalance = DB::table('journal_entry_lines as lines')->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
        ->where('entries.status', 'posted')->where('lines.account_id', $inventoryAccount->id)->selectRaw('SUM(debit-credit) balance')->value('balance');
    expect(bccomp((string) $inventoryBalance, '0', 4))->toBe(0);
    $journals = DB::table('journal_entry_lines')->selectRaw('journal_entry_id, SUM(debit-credit) difference')->groupBy('journal_entry_id')->havingRaw('SUM(debit-credit) <> 0')->count();
    expect($journals)->toBe(0);

    $purchase = app(InvoiceCreationService::class)->createPurchase(Supplier::factory()->create(), $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '2.0000', 'unit_cost' => '6.0000']], $actor);
    app(PurchaseInvoiceService::class)->post($purchase, $actor, true);
    $target = collect($drafts)->first(fn ($invoice): bool => $invoice->fresh()->status === DocumentStatus::Draft);
    app(SalesInvoiceService::class)->post($target, $actor, true);
    $advanceOrder = Order::factory()->create(['customer_id' => $customer->id, 'payment_method' => PaymentMethod::ShamCash, 'status' => OrderStatus::Pending, 'currency' => 'USD', 'grand_total' => '20.0000']);
    $attempt = PaymentAttempt::factory()->for($advanceOrder)->create(['reference' => 'ALLOCATE-'.Str::uuid()]);
    $receipt = app(StorefrontPaymentService::class)->verify($attempt, $actor);
    $advance = $receipt->settlementPayment;
    $originalJournal = $advance->journalEntry->load('lines')->toArray();
    app(OrderService::class)->transition($advanceOrder, OrderStatus::Cancelled, $actor);
    $item = OpenItem::query()->where('source_type', $target->getMorphClass())->where('source_id', $target->id)->firstOrFail();
    $results = stabilizationRace([
        ['mode' => 'allocate', 'settlement' => $advance->id, 'item' => $item->id, 'actor' => $actor->id, 'amount' => '5.0000', 'key' => (string) Str::uuid()],
        ['mode' => 'refund', 'order' => $advanceOrder->id, 'actor' => $actor->id, 'reference' => 'REFUND-ALLOCATE-'.Str::uuid()],
    ]);
    expect(collect($results)->where('outcome', 'accepted')->count())->toBe(1);
    expect($advance->journalEntry->fresh()->load('lines')->toArray())->toBe($originalJournal);
    if ($advance->fresh()->status === 'refunded') {
        expect($advance->fresh()->unapplied_amount)->toBe('0.0000')->and($item->fresh()->outstanding_amount)->toBe('40.0000');
    } else {
        expect($advance->fresh()->unapplied_amount)->toBe('15.0000')->and($item->fresh()->outstanding_amount)->toBe('35.0000');
        expect(fn () => app(StorefrontAdvanceRefundService::class)->confirmExternalRefund($advanceOrder, $actor, 'REFUND-NOT-ALLOWED', true))->toThrow(DomainException::class);
    }
});
