<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SypDenomination;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class InvoiceCreationService
{
    public function __construct(private DocumentNumberService $numbers, private AuditService $audit, private AdminNotificationService $notifications) {}

    public function createFromDeliveredOrder(Order $order, User $actor): SalesInvoice
    {
        if (! $actor->can('sales.create')) {
            throw new DomainException('لا تملك صلاحية إنشاء فاتورة بيع للطلب.');
        }

        return DB::transaction(function () use ($order, $actor): SalesInvoice {
            $lockedOrder = Order::query()->with(['items', 'customer', 'warehouse'])->lockForUpdate()->findOrFail($order->id);
            $existing = SalesInvoice::query()->where('order_id', $lockedOrder->id)->lockForUpdate()->first();

            if ($existing !== null) {
                return $existing;
            }

            if ($lockedOrder->status !== OrderStatus::Delivered
                || $lockedOrder->customer === null || $lockedOrder->warehouse === null || $lockedOrder->items->isEmpty()) {
                throw new DomainException('لا يمكن تحويل الطلب قبل التسليم المؤكد وتوفر العميل والمستودع والبنود.');
            }

            $invoice = SalesInvoice::query()->create([
                'invoice_number' => $this->numbers->next('sales', 'SI'),
                'order_id' => $lockedOrder->id,
                'customer_id' => $lockedOrder->customer_id,
                'warehouse_id' => $lockedOrder->source_warehouse_id,
                'invoice_date' => today()->toDateString(),
                'status' => DocumentStatus::Draft,
                'payment_status' => PaymentStatus::Unpaid,
                'currency' => strtoupper($lockedOrder->currency),
                'syp_denomination' => strtoupper($lockedOrder->currency) === 'SYP' ? SypDenomination::New : null,
                'subtotal' => $lockedOrder->subtotal,
                'discount_total' => $lockedOrder->discount_total,
                'tax_total' => $lockedOrder->tax_total,
                'shipping_total' => $lockedOrder->shipping_total,
                'grand_total' => $lockedOrder->grand_total,
                'notes' => $lockedOrder->notes,
                'created_by' => $actor->id,
            ]);

            foreach ($lockedOrder->items as $item) {
                $invoice->items()->create([
                    'product_variant_id' => $item->product_variant_id,
                    'product_name' => $item->product_name,
                    'sku' => $item->sku,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'original_unit_price' => $item->original_unit_price,
                    'effective_unit_price' => $item->effective_unit_price,
                    'promotion_id' => $item->promotion_id,
                    'bundle_id' => $item->bundle_id,
                    'bundle_quantity' => $item->bundle_quantity,
                    'discount_total' => $item->discount_total,
                    'tax_total' => $item->tax_total,
                    'line_total' => $item->line_total,
                    'attributes_snapshot' => $item->attributes_snapshot,
                ]);
            }

            $this->audit->record('sales_invoice.created_from_order', $invoice, $actor, newValues: ['order_id' => $lockedOrder->id], request: request());

            return $invoice->load('items');
        }, attempts: 3);
    }

    /**
     * @param  list<array{variant_id:int, quantity:string, unit_price:string}>  $lines
     */
    public function createSale(?Customer $customer, Warehouse $warehouse, string $invoiceDate, string $currency, array $lines, User $actor, ?string $notes = null, string $discountTotal = '0.0000', string $taxTotal = '0.0000', string $shippingTotal = '0.0000', ?SypDenomination $sypDenomination = null): SalesInvoice
    {
        return DB::transaction(function () use ($customer, $warehouse, $invoiceDate, $currency, $lines, $actor, $notes, $discountTotal, $taxTotal, $shippingTotal, $sypDenomination): SalesInvoice {
            $currency = strtoupper($currency);

            if (($currency === 'SYP') !== ($sypDenomination !== null)) {
                throw new DomainException('Select an explicit old or new SYP denomination only for SYP invoices.');
            }

            if (! Currency::query()->whereKey($currency)->where('is_active', true)->exists()) {
                throw new DomainException('Sales invoices require an active configured currency.');
            }
            $variants = $this->loadVariants($lines);
            $subtotal = '0.0000';

            foreach ($lines as $line) {
                $subtotal = bcadd($subtotal, bcmul($line['quantity'], $line['unit_price'], 4), 4);
            }
            $grandTotal = bcadd(bcsub($subtotal, $discountTotal, 4), bcadd($taxTotal, $shippingTotal, 4), 4);

            if (bccomp($discountTotal, '0', 4) < 0 || bccomp($discountTotal, $subtotal, 4) > 0 || bccomp($taxTotal, '0', 4) < 0 || bccomp($shippingTotal, '0', 4) < 0 || bccomp($grandTotal, '0', 4) < 0) {
                throw new DomainException('Invoice adjustments are invalid.');
            }

            $invoice = SalesInvoice::query()->create([
                'invoice_number' => $this->numbers->next('sales', 'SI'),
                'customer_id' => $customer?->id,
                'warehouse_id' => $warehouse->id,
                'invoice_date' => $invoiceDate,
                'status' => DocumentStatus::Draft,
                'payment_status' => PaymentStatus::Unpaid,
                'currency' => strtoupper($currency),
                'syp_denomination' => $sypDenomination,
                'subtotal' => $subtotal,
                'discount_total' => $discountTotal,
                'tax_total' => $taxTotal,
                'shipping_total' => $shippingTotal,
                'grand_total' => $grandTotal,
                'notes' => $notes,
                'created_by' => $actor->id,
            ]);

            $allocatedDiscount = '0.0000';
            $lastLineIndex = array_key_last($lines);

            foreach ($lines as $index => $line) {
                $variant = $variants->get($line['variant_id']);
                $grossLineTotal = bcmul($line['quantity'], $line['unit_price'], 4);
                $lineDiscount = $index === $lastLineIndex
                    ? bcsub($discountTotal, $allocatedDiscount, 4)
                    : (bccomp($subtotal, '0', 4) > 0 ? bcdiv(bcmul($discountTotal, $grossLineTotal, 8), $subtotal, 4) : '0.0000');
                $allocatedDiscount = bcadd($allocatedDiscount, $lineDiscount, 4);
                $invoice->items()->create([
                    'product_variant_id' => $variant->id,
                    'product_name' => $variant->product->name,
                    'sku' => $variant->sku,
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'discount_total' => $lineDiscount,
                    'line_total' => bcsub($grossLineTotal, $lineDiscount, 4),
                ]);
            }

            $this->audit->record('sales_invoice.created', $invoice, $actor, newValues: $invoice->only(['invoice_number', 'customer_id', 'warehouse_id', 'grand_total', 'currency', 'syp_denomination']), request: request());
            $this->notifications->publish("invoice.sales:{$invoice->id}", 'general', 'فاتورة بيع جديدة', "تم إنشاء فاتورة البيع {$invoice->invoice_number}", 'admin.sales.show', $invoice->id, 'sales_invoice');

            return $invoice->load('items');
        }, attempts: 3);
    }

    /**
     * @param  list<array{variant_id:int, quantity:string, unit_cost:string}>  $lines
     */
    public function createPurchase(Supplier $supplier, Warehouse $warehouse, string $invoiceDate, string $currency, array $lines, User $actor, ?string $supplierNumber = null, ?string $notes = null, string $discountTotal = '0.0000', string $taxTotal = '0.0000', string $shippingTotal = '0.0000', ?SypDenomination $sypDenomination = null): PurchaseInvoice
    {
        return DB::transaction(function () use ($supplier, $warehouse, $invoiceDate, $currency, $lines, $actor, $supplierNumber, $notes, $discountTotal, $taxTotal, $shippingTotal, $sypDenomination): PurchaseInvoice {
            $currency = strtoupper($currency);

            if (($currency === 'SYP') !== ($sypDenomination !== null)) {
                throw new DomainException('Select an explicit old or new SYP denomination only for SYP invoices.');
            }

            if (! Currency::query()->whereKey($currency)->where('is_active', true)->exists()) {
                throw new DomainException('Purchase invoices require an active configured currency.');
            }

            $variants = $this->loadVariants($lines);
            $subtotal = '0.0000';

            foreach ($lines as $line) {
                $subtotal = bcadd($subtotal, bcmul($line['quantity'], $line['unit_cost'], 4), 4);
            }
            $grandTotal = bcadd(bcsub($subtotal, $discountTotal, 4), bcadd($taxTotal, $shippingTotal, 4), 4);

            if (bccomp($discountTotal, '0', 4) < 0 || bccomp($discountTotal, $subtotal, 4) > 0 || bccomp($taxTotal, '0', 4) < 0 || bccomp($shippingTotal, '0', 4) < 0 || bccomp($grandTotal, '0', 4) < 0) {
                throw new DomainException('Invoice adjustments are invalid.');
            }

            $invoice = PurchaseInvoice::query()->create([
                'invoice_number' => $this->numbers->next('purchase', 'PI'),
                'supplier_invoice_number' => $supplierNumber,
                'supplier_id' => $supplier->id,
                'warehouse_id' => $warehouse->id,
                'invoice_date' => $invoiceDate,
                'status' => DocumentStatus::Draft,
                'payment_status' => PaymentStatus::Unpaid,
                'currency' => $currency,
                'syp_denomination' => $sypDenomination,
                'subtotal' => $subtotal,
                'discount_total' => $discountTotal,
                'tax_total' => $taxTotal,
                'shipping_total' => $shippingTotal,
                'grand_total' => $grandTotal,
                'notes' => $notes,
                'created_by' => $actor->id,
            ]);

            $allocatedDiscount = '0.0000';
            $lastLineIndex = array_key_last($lines);

            foreach ($lines as $index => $line) {
                $variant = $variants->get($line['variant_id']);
                $grossLineTotal = bcmul($line['quantity'], $line['unit_cost'], 4);
                $lineDiscount = $index === $lastLineIndex
                    ? bcsub($discountTotal, $allocatedDiscount, 4)
                    : (bccomp($subtotal, '0', 4) > 0 ? bcdiv(bcmul($discountTotal, $grossLineTotal, 8), $subtotal, 4) : '0.0000');
                $allocatedDiscount = bcadd($allocatedDiscount, $lineDiscount, 4);
                $invoice->items()->create([
                    'product_variant_id' => $variant->id,
                    'product_name' => $variant->product->name,
                    'sku' => $variant->sku,
                    'quantity' => $line['quantity'],
                    'unit_cost' => $line['unit_cost'],
                    'discount_total' => $lineDiscount,
                    'line_total' => bcsub($grossLineTotal, $lineDiscount, 4),
                ]);
            }

            $this->audit->record('purchase_invoice.created', $invoice, $actor, newValues: $invoice->only(['invoice_number', 'supplier_id', 'warehouse_id', 'grand_total', 'currency']), request: request());
            $this->notifications->publish("invoice.purchase:{$invoice->id}", 'general', 'فاتورة شراء جديدة', "تم إنشاء فاتورة الشراء {$invoice->invoice_number}", 'admin.purchases.show', $invoice->id, 'purchase_invoice');

            return $invoice->load('items');
        }, attempts: 3);
    }

    /**
     * @param  list<array{variant_id:int}>  $lines
     * @return Collection<int, ProductVariant>
     */
    private function loadVariants(array $lines)
    {
        if ($lines === []) {
            throw new DomainException('An invoice requires at least one item.');
        }

        $variantIds = collect($lines)->pluck('variant_id')->unique()->values();
        $variants = ProductVariant::query()
            ->with('product')
            ->where('is_active', true)
            ->whereIn('id', $variantIds)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($variants->count() !== $variantIds->count()) {
            throw new DomainException('One or more invoice items are unavailable.');
        }

        return $variants;
    }
}
