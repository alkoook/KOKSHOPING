<?php

namespace Tests\Support;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use Spatie\Permission\Models\Permission;

final class AutomaticCollectionFixture
{
    /** @param array{User, array}|null $shared
     * @return array{Order, User, array, InventoryLevel}
     */
    public static function create(?array $shared = null): array
    {
        if ($shared === null) {
            $actor = User::factory()->create();
            $accounts = PaymentIntegrationTestContext::configure($actor);
            foreach (['orders.update', 'orders.view', 'delivery.confirm', 'orders.reconcile'] as $permission) {
                Permission::findOrCreate($permission, 'web');
                $actor->givePermissionTo($permission);
            }
            foreach (['USD' => $accounts['usd_cash'], 'SYP' => $accounts['syp_cash']] as $currency => $treasury) {
                Setting::query()->create(['key' => 'orders.collection.treasury_'.strtolower($currency), 'value' => (string) $treasury->id, 'type' => 'string', 'group' => 'finance', 'is_public' => false]);
            }
        } else {
            [$actor, $accounts] = $shared;
        }
        $warehouse = Warehouse::factory()->create();
        $variant = ProductVariant::factory()->create(['price' => '20.0000', 'cost' => '6.0000', 'track_inventory' => true]);
        $variant->product->update(['track_inventory' => true]);
        $level = InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
            'quantity' => '10.0000', 'valuation_quantity' => '10.0000', 'valuation_value' => '60.0000', 'valuation_currency_code' => 'USD']);
        ValuedInventoryFixture::attach($level);
        app(InventoryService::class)->reserve($variant, $warehouse, '1.0000');
        $order = Order::factory()->create(['customer_id' => Customer::factory(), 'source_warehouse_id' => $warehouse->id,
            'status' => OrderStatus::Shipped, 'channel' => 'admin', 'order_source' => 'facebook', 'payment_method' => PaymentMethod::CashOnDelivery,
            'currency' => 'USD', 'subtotal' => '20.0000', 'grand_total' => '20.0000']);
        OrderItem::query()->create(['order_id' => $order->id, 'product_variant_id' => $variant->id, 'product_name' => $variant->product->name,
            'sku' => $variant->sku, 'quantity' => '1.0000', 'unit_price' => '20.0000', 'line_total' => '20.0000']);

        return [$order, $actor, $accounts, $level];
    }
}
