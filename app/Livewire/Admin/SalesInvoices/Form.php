<?php

namespace App\Livewire\Admin\SalesInvoices;

use App\Models\Customer;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Services\InvoiceCreationService;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class Form extends Component
{
    public string $variantSearch = '';

    public ?int $customerId = null;

    public ?int $warehouseId = null;

    public string $invoiceDate = '';

    public string $currency = 'USD';

    public string $notes = '';

    public string $discountTotal = '0.0000';

    public string $taxTotal = '0.0000';

    public string $shippingTotal = '0.0000';

    /** @var list<array{variant_id:int, product_name:string, sku:string, quantity:string, unit_price:string}> */
    public array $lines = [];

    public function mount(): void
    {
        $this->invoiceDate = now()->toDateString();
        $this->warehouseId = Warehouse::query()->where('is_active', true)->value('id');
    }

    public function addVariant(int $variantId): void
    {
        abort_unless(auth()->user()->can('sales.create'), 403);

        if (collect($this->lines)->contains('variant_id', $variantId)) {
            $this->addError('variantSearch', 'هذا الصنف مضاف بالفعل.');

            return;
        }

        $variant = ProductVariant::query()->with('product:id,name,price')->where('is_active', true)->findOrFail($variantId);
        $this->lines[] = [
            'variant_id' => $variant->id,
            'product_name' => $variant->product->name,
            'sku' => $variant->sku,
            'quantity' => '1.0000',
            'unit_price' => $variant->effectivePrice(),
        ];
        $this->variantSearch = '';
        $this->resetErrorBag('variantSearch');
    }

    public function removeLine(int $index): void
    {
        abort_unless(auth()->user()->can('sales.create'), 403);
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    public function save(InvoiceCreationService $service): void
    {
        abort_unless(auth()->user()->can('sales.create'), 403);
        $validated = $this->validate([
            'customerId' => ['nullable', 'exists:customers,id'],
            'warehouseId' => ['required', 'exists:warehouses,id'],
            'invoiceDate' => ['required', 'date'],
            'currency' => ['required', 'string', 'size:3'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'discountTotal' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'taxTotal' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'shippingTotal' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.variant_id' => ['required', 'integer', 'distinct', 'exists:product_variants,id'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
        ]);

        if (bccomp($validated['discountTotal'], $this->subtotal, 4) > 0) {
            $this->addError('discountTotal', 'لا يمكن أن يتجاوز الخصم الإجمالي الفرعي.');

            return;
        }

        $lines = collect($validated['lines'])->map(fn (array $line): array => [
            'variant_id' => (int) $line['variant_id'],
            'quantity' => (string) $line['quantity'],
            'unit_price' => (string) $line['unit_price'],
        ])->values()->all();

        $invoice = $service->createSale(
            $validated['customerId'] ? Customer::query()->findOrFail($validated['customerId']) : null,
            Warehouse::query()->findOrFail($validated['warehouseId']),
            $validated['invoiceDate'],
            $validated['currency'],
            $lines,
            auth()->user(),
            $validated['notes'] ?: null,
            $validated['discountTotal'],
            $validated['taxTotal'],
            $validated['shippingTotal'],
        );

        session()->flash('success', "تم إنشاء فاتورة البيع {$invoice->invoice_number} كمسودة.");
        $this->redirectRoute('admin.sales.show', ['invoice' => $invoice], navigate: true);
    }

    public function getSubtotalProperty(): string
    {
        return collect($this->lines)->reduce(
            fn (string $total, array $line): string => bcadd($total, bcmul($this->decimalOrZero($line['quantity'] ?? null), $this->decimalOrZero($line['unit_price'] ?? null), 4), 4),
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

        return bcmul($this->decimalOrZero($line['quantity'] ?? null), $this->decimalOrZero($line['unit_price'] ?? null), 4);
    }

    public function render(): View
    {
        $variants = ProductVariant::query()
            ->with('product:id,name,price')
            ->where('is_active', true)
            ->when($this->variantSearch !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('sku', 'like', '%'.$this->variantSearch.'%')
                ->orWhere('barcode', 'like', '%'.$this->variantSearch.'%')
                ->orWhereHas('product', fn ($query) => $query->where('name', 'like', '%'.$this->variantSearch.'%'))))
            ->orderBy('id')
            ->limit(20)
            ->get();

        return view('livewire.admin.sales-invoices.form', [
            'variants' => $variants,
            'customers' => Customer::query()->where('status', 'active')->orderBy('name')->limit(500)->get(['id', 'name', 'phone']),
            'warehouses' => Warehouse::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ])->layout('layouts.app', ['title' => 'فاتورة بيع جديدة']);
    }

    private function decimalOrZero(mixed $value): string
    {
        $value = (string) $value;

        return preg_match('/^-?\d+(?:\.\d+)?$/', $value) === 1 ? $value : '0';
    }
}
