<?php

namespace App\Livewire\Admin\PurchaseInvoices;

use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\InvoiceCreationService;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class Form extends Component
{
    public string $variantSearch = '';

    public ?int $supplierId = null;

    public ?int $warehouseId = null;

    public string $supplierInvoiceNumber = '';

    public string $invoiceDate = '';

    public string $currency = 'USD';

    public string $notes = '';

    public string $discountTotal = '0.0000';

    public string $taxTotal = '0.0000';

    public string $shippingTotal = '0.0000';

    /** @var list<array{variant_id:int, product_name:string, sku:string, quantity:string, unit_cost:string}> */
    public array $lines = [];

    public function mount(): void
    {
        $this->invoiceDate = now()->toDateString();
        $this->warehouseId = Warehouse::query()->where('is_active', true)->value('id');
    }

    public function addVariant(int $variantId): void
    {
        abort_unless(auth()->user()->can('purchases.create'), 403);

        if (collect($this->lines)->contains('variant_id', $variantId)) {
            $this->addError('variantSearch', 'هذا الصنف مضاف بالفعل.');

            return;
        }

        $variant = ProductVariant::query()->with('product:id,name,cost')->where('is_active', true)->findOrFail($variantId);
        $this->lines[] = [
            'variant_id' => $variant->id,
            'product_name' => $variant->product->name,
            'sku' => $variant->sku,
            'quantity' => '1.0000',
            'unit_cost' => $variant->effectiveCost(),
        ];
        $this->variantSearch = '';
        $this->resetErrorBag('variantSearch');
    }

    public function removeLine(int $index): void
    {
        abort_unless(auth()->user()->can('purchases.create'), 403);
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    public function save(InvoiceCreationService $service): void
    {
        abort_unless(auth()->user()->can('purchases.create'), 403);
        $validated = $this->validate([
            'supplierId' => ['required', 'exists:suppliers,id'],
            'warehouseId' => ['required', 'exists:warehouses,id'],
            'supplierInvoiceNumber' => ['nullable', 'string', 'max:255'],
            'invoiceDate' => ['required', 'date'],
            'currency' => ['required', 'string', 'size:3'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'discountTotal' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'taxTotal' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'shippingTotal' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.variant_id' => ['required', 'integer', 'distinct', 'exists:product_variants,id'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'lines.*.unit_cost' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
        ]);

        if (bccomp($validated['discountTotal'], $this->subtotal, 4) > 0) {
            $this->addError('discountTotal', 'لا يمكن أن يتجاوز الخصم الإجمالي الفرعي.');

            return;
        }

        $lines = collect($validated['lines'])->map(fn (array $line): array => [
            'variant_id' => (int) $line['variant_id'],
            'quantity' => (string) $line['quantity'],
            'unit_cost' => (string) $line['unit_cost'],
        ])->values()->all();

        $invoice = $service->createPurchase(
            Supplier::query()->findOrFail($validated['supplierId']),
            Warehouse::query()->findOrFail($validated['warehouseId']),
            $validated['invoiceDate'],
            $validated['currency'],
            $lines,
            auth()->user(),
            $validated['supplierInvoiceNumber'] ?: null,
            $validated['notes'] ?: null,
            $validated['discountTotal'],
            $validated['taxTotal'],
            $validated['shippingTotal'],
        );

        session()->flash('success', "تم إنشاء فاتورة الشراء {$invoice->invoice_number} كمسودة.");
        $this->redirectRoute('admin.purchases.show', ['invoice' => $invoice], navigate: true);
    }

    public function getSubtotalProperty(): string
    {
        return collect($this->lines)->reduce(
            fn (string $total, array $line): string => bcadd($total, bcmul($this->decimalOrZero($line['quantity'] ?? null), $this->decimalOrZero($line['unit_cost'] ?? null), 4), 4),
            '0.0000',
        );
    }

    public function getGrandTotalProperty(): string
    {
        return bcadd(bcsub($this->subtotal, $this->decimalOrZero($this->discountTotal), 4), bcadd($this->decimalOrZero($this->taxTotal), $this->decimalOrZero($this->shippingTotal), 4), 4);
    }

    public function lineTotal(int $index): string
    {
        $line = $this->lines[$index] ?? [];

        return bcmul($this->decimalOrZero($line['quantity'] ?? null), $this->decimalOrZero($line['unit_cost'] ?? null), 4);
    }

    public function render(): View
    {
        $variants = ProductVariant::query()
            ->with('product:id,name,cost')
            ->where('is_active', true)
            ->when($this->variantSearch !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('sku', 'like', '%'.$this->variantSearch.'%')
                ->orWhere('barcode', 'like', '%'.$this->variantSearch.'%')
                ->orWhereHas('product', fn ($query) => $query->where('name', 'like', '%'.$this->variantSearch.'%'))))
            ->orderBy('id')
            ->limit(20)
            ->get();

        return view('livewire.admin.purchase-invoices.form', [
            'variants' => $variants,
            'suppliers' => Supplier::query()->where('status', 'active')->orderBy('name')->limit(500)->get(['id', 'name', 'phone']),
            'warehouses' => Warehouse::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ])->layout('layouts.app', ['title' => 'فاتورة شراء جديدة']);
    }

    private function decimalOrZero(mixed $value): string
    {
        $value = (string) $value;

        return preg_match('/^-?\d+(?:\.\d+)?$/', $value) === 1 ? $value : '0';
    }
}
