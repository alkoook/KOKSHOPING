<?php

namespace App\Livewire\Admin\SalesInvoices;

use App\Enums\FundOwnership;
use App\Enums\PaymentMethod;
use App\Enums\SypDenomination;
use App\Models\PaymentAllocation;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\TreasuryAccount;
use App\Services\InventoryInspectionService;
use App\Services\InvoicePresentationService;
use App\Services\PaymentService;
use App\Services\ReturnService;
use App\Services\SalesInvoiceAccountingService;
use App\Services\SalesInvoiceDiscountService;
use App\Services\SalesInvoiceService;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;

class Show extends Component
{
    public int $invoiceId;

    public string $paymentAmount = '';

    public string $treasuryAccountId = '';

    public string $paymentDenomination = 'new';

    public string $paymentMethod = 'cash';

    public string $paymentReference = '';

    public string $paymentNotes = '';

    public string $paymentDate = '';

    public string $paymentKey = '';

    public string $refundAmount = '';

    public string $refundTreasuryAmount = '';

    public string $refundKey = '';

    public string $refundReference = '';

    public string $selectedReturnId = '';

    public bool $refundConfirmed = false;

    public string $returnReason = '';

    /** @var array<int, string> */
    public array $returnQuantities = [];

    /** @var array<int, string> */
    public array $returnDispositions = [];

    public string $returnKey = '';

    public string $inspectionItemId = '';

    public string $inspectionQuantity = '';

    public string $inspectionOutcome = 'release';

    public string $inspectionReason = '';

    public string $inspectionKey = '';

    public string $cancellationReason = '';

    public bool $controlTransferredConfirmed = false;

    public string $discountType = 'fixed';

    public string $discountValue = '';

    public string $discountReason = '';

    public string $discountKey = '';

    public function mount(SalesInvoice $invoice): void
    {
        $this->invoiceId = $invoice->id;
        $this->paymentDate = now()->format('Y-m-d\TH:i');
        $this->treasuryAccountId = (string) (TreasuryAccount::query()->where('is_active', true)
            ->where('fund_ownership', FundOwnership::Platform)
            ->orderBy('id')
            ->value('id') ?? '');
        $this->refreshKeys();
        foreach ($invoice->items as $item) {
            $this->returnDispositions[$item->id] = 'sellable';
        }
    }

    public function post(SalesInvoiceService $service): void
    {
        abort_unless(auth()->user()->can('sales.create'), 403);

        try {
            $service->post($this->invoice(), auth()->user(), $this->controlTransferredConfirmed);
            $this->controlTransferredConfirmed = false;
            session()->flash('success', 'تم اعتماد الفاتورة وخصم المخزون.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم اعتماد الفاتورة وخصم المخزون.');
        } catch (DomainException $exception) {
            $this->addError('invoice', UserFacingMessage::fromException($exception));
        }
    }

    public function postDirectPaid(SalesInvoiceService $service): void
    {
        abort_unless(auth()->user()->can('sales.create'), 403);
        $validated = $this->validate([
            'treasuryAccountId' => ['required', 'integer', 'exists:treasury_accounts,id'],
            'paymentMethod' => ['required', Rule::enum(PaymentMethod::class)],
            'paymentKey' => ['required', 'uuid'],
            'controlTransferredConfirmed' => ['accepted'],
        ]);

        try {
            $service->postDirectPaid(
                $this->invoice(),
                TreasuryAccount::query()->findOrFail($validated['treasuryAccountId']),
                PaymentMethod::from($validated['paymentMethod']),
                auth()->user(),
                $this->controlTransferredConfirmed,
                $validated['paymentKey'],
            );
            $this->controlTransferredConfirmed = false;
            $this->paymentKey = (string) Str::uuid();
            $this->dispatch('kok-toast', type: 'success', message: 'تم اعتماد البيع المباشر وقبض قيمته كاملة في الخزينة المحددة.');
        } catch (DomainException $exception) {
            $this->addError('invoice', UserFacingMessage::fromException($exception));
        }
    }

    public function recordPayment(PaymentService $service): void
    {
        abort_unless(auth()->user()->can('sales.create') || auth()->user()->can('accounting.payments.manage'), 403);
        $validated = $this->validate([
            'paymentAmount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'treasuryAccountId' => ['required', 'integer', 'exists:treasury_accounts,id'],
            'paymentDenomination' => ['required', Rule::enum(SypDenomination::class)],
            'paymentMethod' => ['required', Rule::enum(PaymentMethod::class)],
            'paymentReference' => ['nullable', 'string', 'max:255'],
            'paymentNotes' => ['nullable', 'string', 'max:1000'],
            'paymentDate' => ['required', 'date'],
            'paymentKey' => ['required', 'uuid'],
        ]);

        try {
            $account = TreasuryAccount::query()->findOrFail($validated['treasuryAccountId']);
            $service->registerInvoicePayment(
                $this->invoice(),
                $account,
                $validated['paymentAmount'],
                PaymentMethod::from($validated['paymentMethod']),
                auth()->user(),
                $validated['paymentDate'],
                $validated['paymentKey'],
                $account->currency_code === 'SYP' ? SypDenomination::from($validated['paymentDenomination']) : null,
                $validated['paymentReference'] ?: null,
                $validated['paymentNotes'] ?: null,
            );
            $this->reset(['paymentAmount', 'paymentReference', 'paymentNotes']);
            $this->paymentKey = (string) Str::uuid();
            session()->flash('success', 'تم تسجيل الدفعة وتحديث رصيد الفاتورة.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم تسجيل الدفعة وتحديث رصيد الفاتورة.');
        } catch (DomainException $exception) {
            $this->addError('paymentAmount', UserFacingMessage::fromException($exception));
        }
    }

    public function refund(ReturnService $service): void
    {
        abort_unless(auth()->user()->can('sales.refund'), 403);
        $validated = $this->validate([
            'selectedReturnId' => ['required', 'integer', Rule::exists('sales_returns', 'id')->where('sales_invoice_id', $this->invoiceId)],
            'refundAmount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'refundTreasuryAmount' => ['nullable', 'numeric', 'gt:0', 'decimal:0,4'],
            'treasuryAccountId' => ['required', 'integer', 'exists:treasury_accounts,id'],
            'paymentMethod' => ['required', Rule::enum(PaymentMethod::class)],
            'refundReference' => ['required', 'string', 'min:4', 'max:255'],
            'refundConfirmed' => ['accepted'],
            'paymentDate' => ['required', 'date'],
            'refundKey' => ['required', 'uuid'],
        ]);

        try {
            $service->refundSaleReturn(SalesReturn::query()->findOrFail($validated['selectedReturnId']), TreasuryAccount::query()->findOrFail($validated['treasuryAccountId']),
                $validated['refundAmount'], PaymentMethod::from($validated['paymentMethod']), auth()->user(), $validated['paymentDate'], $validated['refundReference'], $validated['refundKey'], true, $validated['refundTreasuryAmount'] ?: null);
            $this->reset(['refundAmount', 'refundTreasuryAmount', 'refundReference', 'refundConfirmed']);
            $this->refundKey = (string) Str::uuid();
            $this->dispatch('kok-toast', type: 'success', message: 'تم توثيق رد المبلغ وخروجه الفعلي من الخزينة.');
        } catch (DomainException $exception) {
            $this->addError('refundAmount', UserFacingMessage::fromException($exception));
        }
    }

    public function createReturn(ReturnService $service): void
    {
        abort_unless(auth()->user()->can('sales.refund'), 403);
        $validated = $this->validate([
            'returnReason' => ['required', 'string', 'min:5', 'max:1000'],
            'returnKey' => ['required', 'uuid'],
            'returnQuantities' => ['required', 'array'],
            'returnQuantities.*' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'returnDispositions' => ['required', 'array'],
            'returnDispositions.*' => ['required', Rule::in(['sellable', 'quarantined', 'damaged'])],
        ]);

        try {
            $service->postSaleReturn($this->invoice(), $validated['returnQuantities'], auth()->user(), $validated['returnReason'], $validated['returnKey'], $validated['returnDispositions']);
            $this->reset(['returnReason', 'returnQuantities']);
            $this->returnKey = (string) Str::uuid();
            $this->dispatch('kok-toast', type: 'success', message: 'تم ترحيل الإشعار الدائن وتصحيح الذمة وتكلفة المخزون.');
        } catch (DomainException $exception) {
            $this->addError('returnQuantities', UserFacingMessage::fromException($exception));
        }
    }

    public function inspectReturn(InventoryInspectionService $service): void
    {
        abort_unless(auth()->user()->can('sales.refund') && auth()->user()->can('inventory.adjust'), 403);
        $validated = $this->validate([
            'inspectionItemId' => ['required', 'integer', 'exists:sales_return_items,id'],
            'inspectionQuantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'inspectionOutcome' => ['required', Rule::in(['release', 'write_off'])],
            'inspectionReason' => ['required', 'string', 'min:5', 'max:1000'],
            'inspectionKey' => ['required', 'uuid'],
        ]);
        $item = SalesReturnItem::query()->whereKey($validated['inspectionItemId'])
            ->whereHas('salesReturn', fn ($query) => $query->where('sales_invoice_id', $this->invoiceId))
            ->firstOrFail();

        try {
            $service->inspect($item, $validated['inspectionQuantity'], $validated['inspectionOutcome'], $validated['inspectionReason'], auth()->user(), $validated['inspectionKey']);
            $this->reset(['inspectionItemId', 'inspectionQuantity', 'inspectionReason']);
            $this->inspectionOutcome = 'release';
            $this->inspectionKey = (string) Str::uuid();
            $this->dispatch('kok-toast', type: 'success', message: 'تم ترحيل نتيجة الفحص وحركة قيمة المخزون.');
        } catch (DomainException $exception) {
            $this->addError('inspectionQuantity', UserFacingMessage::fromException($exception));
        }
    }

    public function cancelInvoice(SalesInvoiceService $service): void
    {
        abort_unless(auth()->user()->can('sales.create'), 403);
        $validated = $this->validate(['cancellationReason' => ['required', 'string', 'min:5', 'max:1000']]);

        try {
            $service->cancel($this->invoice(), auth()->user(), $validated['cancellationReason']);
            $this->reset('cancellationReason');
            session()->flash('success', 'تم إلغاء الفاتورة وعكس حركة المخزون عند الحاجة.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم إلغاء الفاتورة وعكس حركة المخزون عند الحاجة.');
        } catch (DomainException $exception) {
            $this->addError('cancellationReason', UserFacingMessage::fromException($exception));
        }
    }

    public function delete(SalesInvoiceService $service): void
    {
        abort_unless(auth()->user()->can('sales.create'), 403);

        try {
            $service->delete($this->invoice(), auth()->user());
            session()->flash('success', 'تم حذف فاتورة البيع نهائياً.');
            $this->redirectRoute('admin.sales.index', navigate: true);
        } catch (DomainException $exception) {
            $this->addError('invoice', UserFacingMessage::fromException($exception));
        }
    }

    public function archive(SalesInvoiceService $service): void
    {
        abort_unless(auth()->user()->can('sales.create'), 403);

        try {
            $service->archive($this->invoice(), auth()->user());
            $this->dispatch('kok-toast', type: 'success', message: 'تمت أرشفة فاتورة البيع.');
        } catch (DomainException $exception) {
            $this->addError('invoice', UserFacingMessage::fromException($exception));
        }
    }

    public function grantDiscount(SalesInvoiceDiscountService $service): void
    {
        abort_unless(auth()->user()->can('sales.refund'), 403);
        $validated = $this->validate([
            'discountType' => ['required', Rule::in(['fixed', 'percentage'])],
            'discountValue' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'discountReason' => ['nullable', 'string', 'max:1000'],
            'discountKey' => ['required', 'uuid'],
        ]);

        try {
            $service->grantDiscount($this->invoice(), auth()->user(), $validated['discountType'], $validated['discountValue'], trim($validated['discountReason'] ?? '') ?: __('interface.customer_discount_default_reason'), $validated['discountKey']);
            $this->reset(['discountValue', 'discountReason']);
            $this->discountType = 'fixed';
            $this->discountKey = (string) Str::uuid();
            $this->dispatch('kok-toast', type: 'success', message: 'تم منح خصم العميل وترحيل الإشعار الدائن وتصحيح الذمة.');
        } catch (DomainException $exception) {
            $this->addError('discountValue', UserFacingMessage::fromException($exception));
        }
    }

    public function render(InvoicePresentationService $presentation, SalesInvoiceAccountingService $accounting, PaymentService $payments): View
    {
        $invoice = $this->invoice()->load([
            'customer:id,name,phone,email', 'warehouse:id,name', 'creator:id,name', 'postedBy:id,name',
            'items.variant:id,product_id,sku', 'payments.creator:id,name', 'payments.settlementPayment.treasuryAccount', 'returns.items.inspections', 'returns.items.invoiceItem:id,product_name', 'discounts.postedBy:id,name',
        ]);

        $treasuryAccounts = TreasuryAccount::query()
            ->with(['currency', 'ledgerAccount'])
            ->where('is_active', true)
            ->where('fund_ownership', FundOwnership::Platform)
            ->whereHas('currency', fn ($query) => $query->where('is_active', true))
            ->whereHas('ledgerAccount', fn ($query) => $query->where('is_active', true)->where('is_control_account', true)->whereDoesntHave('children'))
            ->orderBy('name')
            ->get();
        $selectedTreasuryAccount = $treasuryAccounts->firstWhere('id', (int) $this->treasuryAccountId);
        $paymentRatePreview = $selectedTreasuryAccount === null
            ? null
            : $payments->previewRates($selectedTreasuryAccount, $invoice->currency, auth()->user(), $this->paymentDate ?: now()->toDateTimeString());
        $accountingSummary = $accounting->overview($invoice, auth()->user());
        $paymentAllocations = $accountingSummary['receivable'] === null
            ? collect()
            : PaymentAllocation::query()->with(['payment.operationalPayment.creator', 'journalEntry'])
                ->where('open_item_id', $accountingSummary['receivable']->id)
                ->orderBy('allocated_on')
                ->orderBy('id')
                ->get();
        $quarantinedItems = $invoice->returns->flatMap->items
            ->filter(fn (SalesReturnItem $item): bool => $item->disposition === 'quarantined'
                && bccomp((string) $item->quantity, (string) $item->inspections->sum('quantity'), 4) > 0);

        return view('livewire.admin.sales-invoices.show', [
            'invoice' => $invoice,
            'methods' => array_values(array_filter(PaymentMethod::cases(), fn (PaymentMethod $method): bool => $method !== PaymentMethod::Credit)),
            'treasuryAccounts' => $treasuryAccounts,
            'paymentRatePreview' => $paymentRatePreview,
            'paymentAllocations' => $paymentAllocations,
            'quarantinedItems' => $quarantinedItems,
            'accountingSummary' => $accountingSummary,
            'documentPresentation' => $presentation->dataForSales($invoice),
        ])
            ->layout('layouts.app', ['title' => $invoice->invoice_number]);
    }

    private function invoice(): SalesInvoice
    {
        return SalesInvoice::query()->findOrFail($this->invoiceId);
    }

    private function refreshKeys(): void
    {
        $this->paymentKey = (string) Str::uuid();
        $this->refundKey = (string) Str::uuid();
        $this->returnKey = (string) Str::uuid();
        $this->inspectionKey = (string) Str::uuid();
        $this->discountKey = (string) Str::uuid();
    }
}
