<?php

namespace App\Livewire\Admin\PurchaseInvoices;

use App\Enums\DocumentStatus;
use App\Enums\FundOwnership;
use App\Enums\PaymentMethod;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Models\Currency;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\TreasuryAccount;
use App\Models\Warehouse;
use App\Services\AdministrativeProductLookupService;
use App\Services\InvoiceCreationService;
use App\Services\PaymentService;
use App\Services\PurchaseInvoiceService;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;

class Form extends Component
{
    public string $variantSearch = '';

    public string $barcodeInput = '';

    public ?int $supplierId = null;

    public ?int $warehouseId = null;

    public ?int $editingInvoiceId = null;

    public string $supplierInvoiceNumber = '';

    public string $invoiceDate = '';

    public string $currency = 'USD';

    public string $sypDenomination = '';

    public string $notes = '';

    public string $discountTotal = '0.0000';

    public string $taxTotal = '0.0000';

    public string $shippingTotal = '0.0000';

    public string $completionAction = 'draft';

    public bool $goodsReceivedAndControlTransferred = false;

    public string $paymentAmount = '';

    public string $treasuryAccountId = '';

    public string $paymentMethod = 'cash';

    public string $paymentDenomination = 'new';

    public string $paymentDate = '';

    public string $paymentReference = '';

    public string $paymentNotes = '';

    public string $paymentKey = '';

    /** @var list<array{variant_id:int, product_name:string, sku:string, quantity:string, unit_cost:string}> */
    public array $lines = [];

    public function mount(?PurchaseInvoice $invoice = null): void
    {
        $this->invoiceDate = now()->toDateString();
        $this->paymentDate = now()->format('Y-m-d\TH:i');
        $this->paymentKey = (string) Str::uuid();
        $this->warehouseId = Warehouse::query()->where('is_active', true)->value('id');

        if ($invoice !== null) {
            abort_unless(auth()->user()->can('purchases.create') && $invoice->status === DocumentStatus::Draft && $invoice->posted_at === null, 403);
            $this->editingInvoiceId = $invoice->id;
            $this->supplierId = $invoice->supplier_id;
            $this->warehouseId = $invoice->warehouse_id;
            $this->supplierInvoiceNumber = $invoice->supplier_invoice_number ?? '';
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
                'unit_cost' => (string) $item->unit_cost,
            ])->all();
        }
    }

    public function addVariant(int $variantId): void
    {
        abort_unless(auth()->user()->can('purchases.create'), 403);

        $variant = ProductVariant::query()->with('product:id,name,cost')->where('is_active', true)->findOrFail($variantId);
        $this->appendVariant($variant, $variant->effectiveCost());
        $this->variantSearch = '';
        $this->resetErrorBag('variantSearch');
        $this->dispatch('product-entry-added');
    }

    public function updatedCurrency(): void
    {
        $this->treasuryAccountId = '';
        $this->sypDenomination = '';
    }

    public function scanBarcode(AdministrativeProductLookupService $lookup): void
    {
        abort_unless(auth()->user()->can('purchases.create'), 403);

        try {
            $variant = $lookup->findByScannedCode($this->barcodeInput);
            $this->appendVariant($variant, $variant->effectiveCost());
            $this->barcodeInput = '';
            $this->resetErrorBag('barcodeInput');
            $this->dispatch('product-entry-added');
        } catch (DomainException $exception) {
            $this->addError('barcodeInput', UserFacingMessage::fromException($exception));
        }
    }

    public function submitProductSearch(string $term, int $highlightedIndex, AdministrativeProductLookupService $lookup): void
    {
        abort_unless(auth()->user()->can('purchases.create'), 403);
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

        $this->appendVariant($variant, $variant->effectiveCost());
        $this->variantSearch = '';
        $this->resetErrorBag('variantSearch');
        $this->dispatch('product-entry-added');
    }

    public function removeLine(int $index): void
    {
        abort_unless(auth()->user()->can('purchases.create'), 403);
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    public function save(InvoiceCreationService $service, PurchaseInvoiceService $purchases, PaymentService $payments): void
    {
        abort_unless(auth()->user()->can('purchases.create'), 403);
        $validated = $this->validate([
            'supplierId' => ['required', 'exists:suppliers,id'],
            'warehouseId' => ['required', 'exists:warehouses,id'],
            'supplierInvoiceNumber' => ['nullable', 'string', 'max:255'],
            'invoiceDate' => ['required', 'date'],
            'currency' => ['required', 'string', 'size:3'],
            'sypDenomination' => ['nullable', 'string', Rule::enum(SypDenomination::class), Rule::requiredIf(strtoupper($this->currency) === 'SYP')],
            'notes' => ['nullable', 'string', 'max:5000'],
            'discountTotal' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'taxTotal' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'shippingTotal' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.variant_id' => ['required', 'integer', 'exists:product_variants,id'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'lines.*.unit_cost' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'completionAction' => ['required', Rule::in(['draft', 'post', 'post_pay', 'post_print', 'post_pay_print'])],
        ]);

        if (bccomp($validated['discountTotal'], $this->subtotal, 4) > 0) {
            $this->addError('discountTotal', 'لا يمكن أن يتجاوز الخصم الإجمالي الفرعي.');

            return;
        }

        $shouldPost = $this->completionAction !== 'draft';
        $shouldPay = in_array($this->completionAction, ['post_pay', 'post_pay_print'], true);
        if ($shouldPost) {
            $this->validate(['goodsReceivedAndControlTransferred' => ['accepted']], [
                'goodsReceivedAndControlTransferred.accepted' => 'أكد استلام البضاعة وانتقال السيطرة قبل اعتماد الشراء.',
            ]);
        }
        if ($shouldPay) {
            $this->validate([
                'paymentAmount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
                'treasuryAccountId' => ['required', 'integer', 'exists:treasury_accounts,id'],
                'paymentMethod' => ['required', Rule::enum(PaymentMethod::class), Rule::notIn([PaymentMethod::Credit->value, PaymentMethod::CashOnDelivery->value, PaymentMethod::Other->value])],
                'paymentDenomination' => ['required', Rule::enum(SypDenomination::class)],
                'paymentDate' => ['required', 'date'],
                'paymentReference' => ['nullable', 'string', 'max:255'],
                'paymentNotes' => ['nullable', 'string', 'max:1000'],
                'paymentKey' => ['required', 'uuid'],
            ]);
            if (bccomp($this->paymentAmount, $this->grandTotal, 4) > 0) {
                $this->addError('paymentAmount', 'المبلغ المدفوع أكبر من إجمالي الفاتورة. صححه قبل الاعتماد.');

                return;
            }
            $selectedAccount = TreasuryAccount::query()->findOrFail($this->treasuryAccountId);
            if ($selectedAccount->currency_code !== strtoupper($validated['currency'])) {
                $this->addError('treasuryAccountId', 'اختر خزينة بعملة الفاتورة. للدفع بعملة أخرى سجّل الدفعة من صفحة الفاتورة بعد اعتمادها.');

                return;
            }
            if (! $this->paymentMethodMatchesTreasury($selectedAccount)) {
                $this->addError('paymentMethod', 'وسيلة الدفع لا تطابق نوع الخزينة المحددة. اختر صندوقاً للنقد أو محفظة لشام كاش أو حساباً بنكياً للتحويل.');

                return;
            }
        }

        $lines = collect($validated['lines'])->map(fn (array $line): array => [
            'variant_id' => (int) $line['variant_id'],
            'quantity' => (string) $line['quantity'],
            'unit_cost' => (string) $line['unit_cost'],
        ])->values()->all();

        try {
            $arguments = [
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
                $validated['sypDenomination'] !== '' ? SypDenomination::from($validated['sypDenomination']) : null,
            ];
            $invoice = DB::transaction(function () use ($service, $purchases, $payments, $arguments, $shouldPost, $shouldPay): PurchaseInvoice {
                $invoice = $this->editingInvoiceId === null
                    ? $service->createPurchase(...$arguments)
                    : $service->updatePurchaseDraft(PurchaseInvoice::query()->findOrFail($this->editingInvoiceId), ...$arguments);

                if ($shouldPost) {
                    $purchases->post($invoice, auth()->user(), $this->goodsReceivedAndControlTransferred);
                    if ($shouldPay) {
                        $account = TreasuryAccount::query()->findOrFail($this->treasuryAccountId);
                        $payments->registerInvoicePayment(
                            $invoice,
                            $account,
                            $this->paymentAmount,
                            PaymentMethod::from($this->paymentMethod),
                            auth()->user(),
                            $this->paymentDate,
                            $this->paymentKey,
                            $account->currency_code === 'SYP' ? SypDenomination::from($this->paymentDenomination) : null,
                            $this->paymentReference ?: null,
                            $this->paymentNotes ?: null,
                        );
                    }
                }

                return $invoice->refresh();
            }, attempts: 3);
        } catch (DomainException $exception) {
            $this->addError($shouldPay ? 'paymentAmount' : 'lines', UserFacingMessage::fromException($exception));

            return;
        }

        $message = $shouldPost
            ? "تم اعتماد فاتورة الشراء {$invoice->invoice_number}".($shouldPay ? ' وتسجيل دفعة المورد الفعلية.' : '.')
            : ($this->editingInvoiceId === null
                ? "تم إنشاء فاتورة الشراء {$invoice->invoice_number} كمسودة."
                : "تم تصحيح مسودة فاتورة الشراء {$invoice->invoice_number}.");
        session()->flash('success', $message);
        $this->dispatch('kok-toast', type: 'success', message: $message);
        $print = in_array($this->completionAction, ['post_print', 'post_pay_print'], true);
        $this->redirectRoute($print ? 'admin.purchases.thermal-print' : 'admin.purchases.show', ['invoice' => $invoice]);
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

    /** @return array{paid:string,remaining:string,status:string} */
    public function getPaymentPreviewProperty(): array
    {
        $paid = in_array($this->completionAction, ['post_pay', 'post_pay_print'], true)
            ? $this->decimalOrZero($this->paymentAmount)
            : '0.0000';
        $remaining = bcsub($this->grandTotal, $paid, 4);

        return [
            'paid' => $paid,
            'remaining' => $remaining,
            'status' => match (true) {
                bccomp($remaining, '0', 4) < 0 => 'المبلغ يتجاوز الإجمالي',
                bccomp($paid, '0', 4) === 0 => 'غير مدفوعة / على الحساب',
                bccomp($remaining, '0', 4) === 0 => 'مدفوعة بالكامل',
                default => 'مدفوعة جزئياً',
            },
        ];
    }

    public function lineTotal(int $index): string
    {
        $line = $this->lines[$index] ?? [];

        return bcmul($this->decimalOrZero($line['quantity'] ?? null), $this->decimalOrZero($line['unit_cost'] ?? null), 4);
    }

    public function render(): View
    {
        $variants = app(AdministrativeProductLookupService::class)->search($this->variantSearch);

        return view('livewire.admin.purchase-invoices.form', [
            'variants' => $variants,
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->get(['code', 'name']),
            'suppliers' => Supplier::query()->where('status', 'active')->orderBy('name')->limit(500)->get(['id', 'name', 'phone']),
            'warehouses' => Warehouse::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'treasuryAccounts' => TreasuryAccount::query()->where('is_active', true)->where('fund_ownership', FundOwnership::Platform)->where('currency_code', $this->currency)->orderBy('name')->get(['id', 'name', 'currency_code']),
            'paymentMethods' => array_values(array_filter(PaymentMethod::cases(), fn (PaymentMethod $method): bool => ! in_array($method, [PaymentMethod::Credit, PaymentMethod::CashOnDelivery, PaymentMethod::Other], true))),
        ])->layout('layouts.app', ['title' => $this->editingInvoiceId === null ? 'فاتورة شراء جديدة' : 'تعديل مسودة فاتورة شراء']);
    }

    private function decimalOrZero(mixed $value): string
    {
        $value = (string) $value;

        return preg_match('/^-?\d+(?:\.\d+)?$/', $value) === 1 ? $value : '0';
    }

    private function paymentMethodMatchesTreasury(TreasuryAccount $account): bool
    {
        $method = PaymentMethod::from($this->paymentMethod);

        return match ($account->type) {
            TreasuryAccountType::Cashbox => $method === PaymentMethod::Cash,
            TreasuryAccountType::Wallet => in_array($method, [PaymentMethod::Wallet, PaymentMethod::ShamCash], true),
            TreasuryAccountType::Bank => in_array($method, [PaymentMethod::BankTransfer, PaymentMethod::Card], true),
            default => false,
        };
    }

    private function appendVariant(ProductVariant $variant, string $unitCost): void
    {
        foreach ($this->lines as $index => $line) {
            if ((int) $line['variant_id'] === $variant->id && bccomp((string) $line['unit_cost'], $unitCost, 4) === 0) {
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
            'unit_cost' => $unitCost,
        ];
    }
}
