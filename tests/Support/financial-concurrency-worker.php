<?php

use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\SettlementPayment;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\SalesInvoiceService;
use App\Services\StorefrontAdvanceRefundService;
use App\Services\StorefrontPaymentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = DB::connection();
if (! $app->environment('testing') || $db->getDriverName() !== 'mysql'
    || $db->getConfig('host') !== '127.0.0.1' || (string) $db->getConfig('port') !== '23316'
    || ! preg_match('/^kokilo_final_test_[a-f0-9]{8}$/', $db->getDatabaseName())
    || ! str_contains(str_replace('\\', '/', $db->selectOne('SELECT @@datadir path')->path), '/Temp/kokilo-dual-')) {
    throw new RuntimeException('Unsafe concurrency database.');
}
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
file_put_contents($input['barrier'].'.ready', 'ready');
$deadline = microtime(true) + 30;
while (! is_file($input['release'])) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Concurrency barrier timed out.');
    }
    usleep(10000);
}
try {
    if ($input['mode'] === 'deliver') {
        $result = app(OrderService::class)->transition(Order::findOrFail($input['order']), OrderStatus::Delivered, User::findOrFail($input['actor']));
    } elseif ($input['mode'] === 'post_invoice') {
        $result = app(SalesInvoiceService::class)->post(SalesInvoice::findOrFail($input['invoice']), User::findOrFail($input['actor']), true);
    } elseif ($input['mode'] === 'pay_invoice') {
        $result = app(PaymentService::class)->registerInvoicePayment(SalesInvoice::findOrFail($input['invoice']), TreasuryAccount::findOrFail($input['treasury']), $input['amount'], PaymentMethod::Cash, User::findOrFail($input['actor']), $input['paid_at'], $input['key']);
    } elseif ($input['mode'] === 'allocate') {
        $result = app(PaymentService::class)->allocateAdvance(SettlementPayment::findOrFail($input['settlement']), [[
            'open_item' => OpenItem::findOrFail($input['item']), 'payment_amount' => $input['amount'], 'document_amount' => $input['amount'], 'idempotency_key' => $input['key'],
        ]], today()->toDateString(), User::findOrFail($input['actor']))[0];
    } elseif ($input['mode'] === 'verify') {
        $result = app(StorefrontPaymentService::class)->verify(PaymentAttempt::findOrFail($input['attempt']), User::findOrFail($input['actor']));
    } elseif ($input['mode'] === 'refund') {
        $result = app(StorefrontAdvanceRefundService::class)->confirmExternalRefund(Order::findOrFail($input['order']), User::findOrFail($input['actor']), $input['reference'], true);
    } else {
        $variant = ProductVariant::findOrFail($input['variant']);
        $warehouse = Warehouse::findOrFail($input['warehouse']);
        $service = app(InventoryService::class);
        $result = match ($input['mode']) {
            'reserve' => $service->reserve($variant, $warehouse, $input['quantity']),
            'sale' => $service->adjust($variant, $warehouse, bcmul($input['quantity'], '-1', 4), InventoryMovementType::Sale, idempotencyKey: $input['key']),
            'commit' => $service->commitReservation($variant, $warehouse, $input['quantity'], Order::findOrFail($input['order']), null, $input['key']),
        };
    }
    echo json_encode(['outcome' => 'accepted', 'id' => $result->id, 'connection' => $db->selectOne('SELECT CONNECTION_ID() id')->id]);
} catch (DomainException) {
    echo json_encode(['outcome' => 'rejected', 'connection' => $db->selectOne('SELECT CONNECTION_ID() id')->id]);
}
