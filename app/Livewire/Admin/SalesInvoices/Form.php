<?php

namespace App\Livewire\Admin\SalesInvoices;

use App\Enums\DocumentStatus;
use App\Enums\FundOwnership;
use App\Enums\PaymentMethod;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\TreasuryAccount;
use App\Models\Warehouse;
use App\Services\AdministrativeProductLookupService;
use App\Services\InvoiceCreationService;
use App\Services\PaymentService;
use App\Services\SalesInvoiceService;
use App\Services\StorefrontSettings;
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

    public string $completionAction = 'draft';

    public bool $controlTransferredConfirmed = false;

    public string $paymentAmount = '';

    public string $treasuryAccountId = '';

    public string $paymentMethod = 'cash';

    public string $paymentDenomination = 'new';

    public string $paymentDate = '';

    public string $paymentReference = '';

    public string $paymentNotes = '';

    public string $paymentKey = '';

    /** @var list<array{variant_id:int, product_name:string, sku:string, quantity:string, unit_price:string}> */
    public array $lines = [];

    public function mount(?SalesInvoice $invoice = null): void
    {
        $this->invoiceDate = now()->toDateString();
        $this->paymentDate = now()->format('Y-m-d\TH:i');
        $this->paymentKey = (string) Str::uuid();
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
        $this->treasuryAccountId = '';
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

    public function useCurrentPrice(int $index): void
    {
        abort_unless(auth()->user()->can('sales.create'), 403);
        if (! isset($this->lines[$index]['variant_id'])) {
            return;
        }

        $variant = ProductVariant::query()->with('product:id,name,price,price_syp')->findOrFail($this->lines[$index]['variant_id']);
        $price = $variant->effectivePrice($this->currency);
        if (bccomp($price, '0', 4) <= 0) {
            $this->addError("lines.$index.unit_price", 'لا يوجد سعر بيع معتمد لهذا الصنف بعملة الفاتورة. حدد السعر من إدارة المنتجات أولاً.');

            return;
        }

        $this->lines[$index]['unit_price'] = $price;
        $this->resetErrorBag("lines.$index.unit_price");
    }

    public function save(InvoiceCreationService $service, SalesInvoiceService $sales, PaymentService $payments): void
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
            'completionAction' => ['required', Rule::in(['draft', 'post', 'post_pay', 'post_print', 'post_pay_print'])],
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

        $shouldPost = $this->completionAction !== 'draft';
        $shouldPay = in_array($this->completionAction, ['post_pay', 'post_pay_print'], true);
        if ($shouldPost) {
            $this->validate(['controlTransferredConfirmed' => ['accepted']], [
                'controlTransferredConfirmed.accepted' => 'أكد تسليم البضاعة وانتقال السيطرة قبل اعتماد الفاتورة.',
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
                $this->addError('paymentAmount', 'المبلغ المقبوض أكبر من إجمالي الفاتورة. صححه قبل الاعتماد.');

                return;
            }
            $selectedAccount = TreasuryAccount::query()->findOrFail($this->treasuryAccountId);
            if ($selectedAccount->currency_code !== strtoupper($validated['currency'])) {
                $this->addError('treasuryAccountId', 'اختر خزينة بعملة الفاتورة. للقبض بعملة أخرى سجّل الدفعة من صفحة الفاتورة بعد اعتمادها.');

                return;
            }
            if (! $this->paymentMethodMatchesTreasury($selectedAccount)) {
                $this->addError('paymentMethod', 'وسيلة القبض لا تطابق نوع الخزينة المحددة. اختر صندوقاً للنقد أو محفظة لشام كاش أو حساباً بنكياً للتحويل.');

                return;
            }
        }
        if ($shouldPost && empty($validated['customerId']) && ! $shouldPay) {
            $this->addError('customerId', 'البيع المباشر دون عميل يتطلب قبض القيمة كاملة عند الاعتماد. اختر القبض أو اربط الفاتورة بعميل.');

            return;
        }
        if ($shouldPay && empty($validated['customerId']) && bccomp($this->paymentAmount, $this->grandTotal, 4) !== 0) {
            $this->addError('paymentAmount', 'البيع المباشر دون عميل يتطلب قبض كامل الإجمالي. للدفعة الجزئية اختر عميلاً.');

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
            $invoice = DB::transaction(function () use ($service, $sales, $payments, $arguments, $shouldPost, $shouldPay): SalesInvoice {
                $invoice = $this->editingInvoiceId === null
                    ? $service->createSale(...$arguments)
                    : $service->updateSaleDraft(SalesInvoice::query()->findOrFail($this->editingInvoiceId), ...$arguments);

                if ($shouldPost) {
                    if ($shouldPay && $invoice->customer_id === null) {
                        $sales->postDirectPaid(
                            $invoice,
                            TreasuryAccount::query()->findOrFail($this->treasuryAccountId),
                            PaymentMethod::from($this->paymentMethod),
                            auth()->user(),
                            $this->controlTransferredConfirmed,
                            $this->paymentKey,
                            $this->paymentReference ?: null,
                            $this->paymentNotes ?: null,
                            $this->paymentDate,
                        );
                    } else {
                        $sales->post($invoice, auth()->user(), $this->controlTransferredConfirmed);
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
                }

                return $invoice->refresh();
            }, attempts: 3);
        } catch (DomainException $exception) {
            $this->addError($shouldPay ? 'paymentAmount' : 'lines', UserFacingMessage::fromException($exception));

            return;
        }

        $message = $shouldPost
            ? "تم اعتماد فاتورة البيع {$invoice->invoice_number}".($shouldPay ? ' وتسجيل القبض الفعلي.' : '.')
            : ($this->editingInvoiceId === null
                ? "تم إنشاء فاتورة البيع {$invoice->invoice_number} كمسودة."
                : "تم تصحيح مسودة فاتورة البيع {$invoice->invoice_number}.");
        session()->flash('success', $message);
        $this->dispatch('kok-toast', type: 'success', message: $message);
        $print = in_array($this->completionAction, ['post_print', 'post_pay_print'], true);
        $this->redirectRoute($print ? 'admin.sales.thermal-print' : 'admin.sales.show', ['invoice' => $invoice]);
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
            'treasuryAccounts' => TreasuryAccount::query()->where('is_active', true)->where('fund_ownership', FundOwnership::Platform)->where('currency_code', $this->currency)->orderBy('name')->get(['id', 'name', 'currency_code']),
            'paymentMethods' => array_values(array_filter(PaymentMethod::cases(), fn (PaymentMethod $method): bool => ! in_array($method, [PaymentMethod::Credit, PaymentMethod::CashOnDelivery, PaymentMethod::Other], true))),
        ])->layout('layouts.app', ['title' => $this->editingInvoiceId === null ? 'فاتورة بيع جديدة' : 'تعديل مسودة فاتورة بيع']);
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
