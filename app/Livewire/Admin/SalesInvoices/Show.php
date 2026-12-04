<?php

namespace App\Livewire\Admin\SalesInvoices;

use App\Enums\FundOwnership;
use App\Enums\PaymentMethod;
use App\Enums\SypDenomination;
use App\Models\PaymentAllocation;
use App\Models\SalesInvoice;
use App\Models\TreasuryAccount;
use App\Services\InvoicePresentationService;
use App\Services\PaymentService;
use App\Services\ReturnService;
use App\Services\SalesInvoiceAccountingService;
use App\Services\SalesInvoiceService;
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

    public string $refundKey = '';

    public string $returnReason = '';

    /** @var array<int, string> */
    public array $returnQuantities = [];

    public string $returnKey = '';

    public string $cancellationReason = '';

    public bool $controlTransferredConfirmed = false;

    public function mount(SalesInvoice $invoice): void
    {
        $this->invoiceId = $invoice->id;
        $this->paymentDate = now()->format('Y-m-d\TH:i');
        $this->treasuryAccountId = (string) (TreasuryAccount::query()->where('is_active', true)
            ->where('fund_ownership', FundOwnership::Platform)
            ->orderBy('id')
            ->value('id') ?? '');
        $this->refreshKeys();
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
            $this->addError('invoice', $exception->getMessage());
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
            $this->addError('paymentAmount', $exception->getMessage());
        }
    }

    public function refund(PaymentService $service): void
    {
        abort_unless(auth()->user()->can('sales.refund'), 403);
        $validated = $this->validate([
            'refundAmount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'paymentMethod' => ['required', Rule::enum(PaymentMethod::class)],
            'paymentReference' => ['nullable', 'string', 'max:255'],
            'paymentNotes' => ['nullable', 'string', 'max:1000'],
            'paymentDate' => ['required', 'date'],
            'refundKey' => ['required', 'uuid'],
        ]);

        try {
            $service->refundSale($this->invoice(), $validated['refundAmount'], PaymentMethod::from($validated['paymentMethod']), auth()->user(), $validated['paymentDate'], $validated['paymentReference'] ?: null, $validated['paymentNotes'] ?: null, $validated['refundKey']);
            $this->reset('refundAmount');
            $this->refundKey = (string) Str::uuid();
            session()->flash('success', 'تم تسجيل رد المبلغ ماليًا.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم تسجيل رد المبلغ ماليًا.');
        } catch (DomainException $exception) {
            $this->addError('refundAmount', $exception->getMessage());
        }
    }

    public function createReturn(ReturnService $service): void
    {
        abort_unless(auth()->user()->can('sales.refund'), 403);
        $validated = $this->validate([
            'returnReason' => ['required', 'string', 'max:1000'],
            'returnQuantities' => ['required', 'array'],
            'returnQuantities.*' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            'returnKey' => ['required', 'uuid'],
        ]);

        try {
            $return = $service->postSaleReturn($this->invoice(), $validated['returnQuantities'], auth()->user(), $validated['returnReason'], $validated['returnKey']);
            $this->reset(['returnReason', 'returnQuantities']);
            $this->returnKey = (string) Str::uuid();
            session()->flash('success', "تم اعتماد مرتجع البيع {$return->return_number} وإعادة المخزون.");
            $this->dispatch('kok-toast', type: 'success', message: "تم اعتماد مرتجع البيع {$return->return_number} وإعادة المخزون.");
        } catch (DomainException $exception) {
            $this->addError('returnQuantities', $exception->getMessage());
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
            $this->addError('cancellationReason', $exception->getMessage());
        }
    }

    public function render(InvoicePresentationService $presentation, SalesInvoiceAccountingService $accounting, PaymentService $payments): View
    {
        $invoice = $this->invoice()->load([
            'customer:id,name,phone,email', 'warehouse:id,name', 'creator:id,name', 'postedBy:id,name',
            'items.variant:id,product_id,sku', 'payments.creator:id,name', 'payments.settlementPayment.treasuryAccount', 'returns.items',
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

        return view('livewire.admin.sales-invoices.show', [
            'invoice' => $invoice,
            'methods' => array_values(array_filter(PaymentMethod::cases(), fn (PaymentMethod $method): bool => $method !== PaymentMethod::Credit)),
            'treasuryAccounts' => $treasuryAccounts,
            'paymentRatePreview' => $paymentRatePreview,
            'paymentAllocations' => $paymentAllocations,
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
    }
}
