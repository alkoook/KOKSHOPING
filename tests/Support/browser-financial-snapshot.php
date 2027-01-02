<?php

use App\Models\DeliveryCompanyCollection;
use App\Models\FinancialPeriod;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\TreasuryAccount;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$connection = DB::connection();
if (! in_array($app->environment(), ['testing', 'local'], true) || $app->configurationIsCached()
    || $connection->getDriverName() !== 'mysql' || $connection->getConfig('host') !== '127.0.0.1'
    || (string) $connection->getConfig('port') !== '23316' || $connection->getConfig('url')
    || ! preg_match('/^kokilo_workflow_test_[a-f0-9]{8}$/', $connection->getDatabaseName())) {
    throw new RuntimeException('Unsafe browser verification database.');
}
$variant = ProductVariant::query()->where('sku', 'QD-LAMP-STD')->firstOrFail();
$orders = [];
foreach (json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR) as $id) {
    $order = Order::findOrFail((int) $id);
    $invoice = $order->salesInvoice()->firstOrFail();
    $item = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail();
    $orders[] = ['order' => $order->id, 'status' => $order->status->value, 'payment_status' => $order->payment_status->value,
        'invoice' => $invoice->id, 'invoice_status' => $invoice->status->value, 'invoice_payment_status' => $invoice->payment_status->value,
        'invoice_count' => $order->salesInvoice()->count(), 'outstanding' => $item->outstanding_amount,
        'collection_count' => DeliveryCompanyCollection::query()->where('order_id', $order->id)->count()];
}
$unbalanced = $connection->table('journal_entry_lines')->selectRaw('journal_entry_id')->groupBy('journal_entry_id')->havingRaw('SUM(debit-credit) <> 0')->get()->count();
echo json_encode(['database' => $connection->getDatabaseName(), 'orders' => $orders, 'unbalanced_journals' => $unbalanced,
    'year' => now()->format('Y'),
    'open_periods' => FinancialPeriod::query()->where('status', 'open')->whereDate('starts_on', '<=', today())->whereDate('ends_on', '>=', today())->count(),
    'cash' => (string) TreasuryAccount::query()->where('type', 'cashbox')->where('currency_code', 'USD')->sum('balance'),
    'stock' => (string) $variant->inventoryLevels()->sum('quantity')]);
