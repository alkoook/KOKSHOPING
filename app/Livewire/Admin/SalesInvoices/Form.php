<?php

namespace App\Livewire\Admin\SalesInvoices;

use App\Enums\DocumentStatus;
use App\Enums\SypDenomination;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\Warehouse;
use App\Services\AdministrativeProductLookupService;
use App\Services\InvoiceCreationService;
use App\Services\StorefrontSettings;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class Form extends Component
{
    public string $variantSearch = '';

    public string $barcodeInput = '';

    public ?int $customerId = null;

    public ?int $warehouseId = null;

    public string $invoiceDate = '';

    public string $currency = 'USD';

    public ?int $editingInvoiceId = null;

    public string $sypDenomination = '';

    public string $notes = '';

    public string $discountTotal = '0.0000';

    public string $taxTotal = '0.0000';

    public string $shippingTotal = '0.0000';

    /** @var list<array{variant_id:int, product_name:string, sku:string, quantity:string, unit_price:string}> */
    public array $lines = [];

    public function mount(?SalesInvoice $invoice = null): void
    {
        $this->invoiceDate = now()->toDateString();
        $this->warehouseId = Warehouse::query()->where('is_active', true)->value('id');
        $this->currency = app(StorefrontSettings::class)->get('currency.default', 'USD') ?: 'USD';

        if ($invoice !== null) {
            abort_unless(auth()->user()->can('sales.create') && $invoice->status === DocumentStatus::Draft && $invoice->order_id === null, 403);
            $this->editingInvoiceId = $invoice->id;
            $this->customerId = $invoice->customer_id;
            $this->warehouseId = $invoice->warehouse_id;
            $this->invoiceDate = $invoice->invoice_date->toDateString();
            $this->currency = $invoice->currency;
            $this->sypDenomination = $invoice->syp_denomination?->value ?? '';
            $this->notes = $invoice->notes ?? '';
            $this->discountTotal = (string) $invoice->discount_total;
            $this->taxTotal = (string) $invoice->tax_total;
            $this->shippingTotal = (string) $invoice->shipping_total;
            $this->lines = $invoice->items()->get()->map(fn ($item): array => [
                'variant_id' => $item->product_variant_id,
                'product_name' => $item->product_name,
                'sku' => $item->sku,
                'quantity' => (string) $item->quantity,
                'unit_price' => (string) $item->unit_price,
            ])->all();
        }
    }

    public function updatedCurrency(): void
    {
        foreach ($this->lines as $index => $line) {
            $variant = ProductVariant::query()->with('product:id,name,price,price_syp')->find($line['variant_id']);
            if ($variant !== null) {
                $this->lines[$index]['unit_price'] = $variant->effectivePrice($this->currency);
            }
        }
        $this->sypDenomination = '';
        $this->dispatch('kok-toast', type: 'info', message: 'تغيرت العملة؛ راجع أسعار البنود قبل الحفظ.');
    }

    public function addVariant(int $variantId): void
    {
        abort_unless(auth()->user()->can('sales.create'), 403);

        $variant = ProductVariant::query()->with('product:id,name,price,price_syp')->where('is_active', true)->findOrFail($variantId);
        $this->appendVariant($variant, $variant->effectivePrice($this->currency));
        $this->variantSearch = '';
        $this->resetErrorBag('variantSearch');
        $this->dispatch('product-entry-added');
    }

    public function scanBarcode(AdministrativeProductLookupService $lookup): void
    {
        abort_unless(auth()->user()->can('sales.create'), 403);

        try {
            $variant = $lookup->findByScannedCode($this->barcodeInput);
            $this->appendVariant($variant, $variant->effectivePrice($this->currency));
            $this->barcodeInput = '';
            $this->resetErrorBag('barcodeInput');
            $this->dispatch('product-entry-added');
        } catch (DomainException $exception) {
            $this->addError('barcodeInput', UserFacingMessage::fromException($exception));
        }
    }

    public function submitProductSearch(string $term, int $highlightedIndex, AdministrativeProductLookupService $lookup): void
    {
        abort_unless(auth()->user()->can('sales.create'), 403);
        $term = trim($term);
        if ($term === '' || mb_strlen($term) > 255) {
            $this->addError('variantSearch', 'أدخل اسم منتج أو رمز SKU أو باركود صالحاً.');

            return;
        }

        $variant = $lookup->findExactCode($term) ?? $lookup->search($term)->get(max(0, $highlightedIndex));
        if ($variant === null) {
            $this->addError('variantSearch', 'لم يُعثر على صنف مطابق؛ راجع الاسم أو الباركود.');

            return;
        }

        $this->appendVariant($variant, $variant->effectivePrice($this->currency));
        $this->variantSearch = '';
        $this->resetErrorBag('variantSearch');
        $this->dispatch('product-entry-added');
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
            'sypDenomination' => ['nullable', 'in:old,new'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'discountTotal' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'taxTotal' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'shippingTotal' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.variant_id' => ['required', 'integer', 'exists:product_variants,id'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'lines.*.unit_price' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
        ], [
            'lines.*.unit_price.gt' => 'سعر البيع صفري؛ اختر سعراً صحيحاً للمتغير والعملة قبل حفظ الفاتورة.',
        ]);

        if (($validated['currency'] === 'SYP' && $validated['sypDenomination'] === '')
            || ($validated['currency'] !== 'SYP' && $validated['sypDenomination'] !== '')) {
            $this->addError('sypDenomination', 'حدد تسمية الليرة صراحةً لفواتير SYP فقط.');

            return;
        }

        if (bccomp($validated['discountTotal'], $this->subtotal, 4) > 0) {
            $this->addError('discountTotal', 'لا يمكن أن يتجاوز الخصم الإجمالي الفرعي.');

            return;
        }

        $lines = collect($validated['lines'])->map(fn (array $line): array => [
            'variant_id' => (int) $line['variant_id'],
            'quantity' => (string) $line['quantity'],
            'unit_price' => (string) $line['unit_price'],
        ])->values()->all();

        try {
            $arguments = [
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
                $validated['sypDenomination'] === '' ? null : SypDenomination::from($validated['sypDenomination']),
            ];
            $invoice = $this->editingInvoiceId === null
                ? $service->createSale(...$arguments)
                : $service->updateSaleDraft(SalesInvoice::query()->findOrFail($this->editingInvoiceId), ...$arguments);
        } catch (DomainException $exception) {
            $this->addError('lines', UserFacingMessage::fromException($exception));

            return;
        }

        $message = $this->editingInvoiceId === null
            ? "تم إنشاء فاتورة البيع {$invoice->invoice_number} كمسودة."
            : "تم تصحيح مسودة فاتورة البيع {$invoice->invoice_number}.";
        session()->flash('success', $message);
        $this->dispatch('kok-toast', type: 'success', message: $message);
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
        $variants = app(AdministrativeProductLookupService::class)->search($this->variantSearch);

        return view('livewire.admin.sales-invoices.form', [
            'variants' => $variants,
            'customers' => Customer::query()->where('status', 'active')->where(fn ($query) => $query->whereNull('code')->orWhere('code', '!=', 'KOKILO-SYSTEM-WALKIN'))->orderBy('name')->limit(500)->get(['id', 'name', 'phone']),
            'warehouses' => Warehouse::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->get(['code', 'name']),
        ])->layout('layouts.app', ['title' => $this->editingInvoiceId === null ? 'فاتورة بيع جديدة' : 'تعديل مسودة فاتورة بيع']);
    }

    private function decimalOrZero(mixed $value): string
    {
        $value = (string) $value;

        return preg_match('/^-?\d+(?:\.\d+)?$/', $value) === 1 ? $value : '0';
    }

    private function appendVariant(ProductVariant $variant, string $unitPrice): void
    {
        foreach ($this->lines as $index => $line) {
            if ((int) $line['variant_id'] === $variant->id && bccomp((string) $line['unit_price'], $unitPrice, 4) === 0) {
                $this->lines[$index]['quantity'] = bcadd((string) $line['quantity'], '1.0000', 4);

                return;
            }
        }

        $options = $variant->options->map(fn ($option): string => $option->attribute->name.': '.$option->label)->join(', ');
        $this->lines[] = [
            'variant_id' => $variant->id,
            'product_name' => $variant->product->name.($options === '' ? '' : ' — '.$options),
            'sku' => $variant->sku,
            'quantity' => '1.0000',
            'unit_price' => $unitPrice,
        ];
    }
}
