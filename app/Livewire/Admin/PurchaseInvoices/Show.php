<?php

namespace App\Livewire\Admin\PurchaseInvoices;

use App\Enums\FundOwnership;
use App\Enums\PaymentMethod;
use App\Enums\SypDenomination;
use App\Models\PaymentAllocation;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Models\TreasuryAccount;
use App\Services\InvoicePresentationService;
use App\Services\PaymentService;
use App\Services\PurchaseInvoiceAccountingService;
use App\Services\PurchaseInvoiceService;
use App\Services\ReturnService;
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

    public string $returnReason = '';

    /** @var array<int, string> */
    public array $returnQuantities = [];

    public string $returnKey = '';

    public string $reimbursementReturnId = '';

    public string $reimbursementAmount = '';

    public string $reimbursementTreasuryAmount = '';

    public string $reimbursementReference = '';

    public string $reimbursementMethod = 'bank_transfer';

    public string $reimbursementKey = '';

    public bool $reimbursementConfirmed = false;

    public string $cancellationReason = '';

    public bool $goodsReceivedAndControlTransferred = false;

    public function mount(PurchaseInvoice $invoice): void
    {
        $this->invoiceId = $invoice->id;
        $this->paymentDate = now()->format('Y-m-d\TH:i');
        $this->treasuryAccountId = (string) (TreasuryAccount::query()->where('is_active', true)
            ->where('fund_ownership', FundOwnership::Platform)
            ->orderBy('id')
            ->value('id') ?? '');
        $this->paymentKey = (string) Str::uuid();
        $this->returnKey = (string) Str::uuid();
        $this->reimbursementKey = (string) Str::uuid();
    }

    public function post(PurchaseInvoiceService $service): void
    {
        abort_unless(auth()->user()->can('purchases.create'), 403);

        try {
            $service->post($this->invoice(), auth()->user(), $this->goodsReceivedAndControlTransferred);
            $this->goodsReceivedAndControlTransferred = false;
            session()->flash('success', 'تم اعتماد الفاتورة وتسجيل استلام المخزون وذمة المورد.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم اعتماد الفاتورة وتسجيل استلام المخزون وذمة المورد.');
        } catch (DomainException $exception) {
            $this->addError('invoice', UserFacingMessage::fromException($exception));
        }
    }

    public function recordPayment(PaymentService $service): void
    {
        abort_unless(auth()->user()->can('purchases.create') || auth()->user()->can('accounting.payments.manage'), 403);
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
            session()->flash('success', 'تم تسجيل دفعة المورد وتحديث الرصيد.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم تسجيل دفعة المورد وتحديث الرصيد.');
        } catch (DomainException $exception) {
            $this->addError('paymentAmount', UserFacingMessage::fromException($exception));
        }
    }

    public function createReturn(ReturnService $service): void
    {
        abort_unless(auth()->user()->can('purchases.return'), 403);
        $validated = $this->validate([
            'returnReason' => ['required', 'string', 'min:5', 'max:1000'],
            'returnKey' => ['required', 'uuid'],
            'returnQuantities' => ['required', 'array'],
            'returnQuantities.*' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
        ]);

        try {
            $service->postPurchaseReturn($this->invoice(), $validated['returnQuantities'], auth()->user(), $validated['returnReason'], $validated['returnKey']);
            $this->reset(['returnReason', 'returnQuantities']);
            $this->returnKey = (string) Str::uuid();
            $this->dispatch('kok-toast', type: 'success', message: 'تم ترحيل الإشعار المدين وتصحيح ذمة المورد والمخزون.');
        } catch (DomainException $exception) {
            $this->addError('returnQuantities', UserFacingMessage::fromException($exception));
        }
    }

    public function receiveReimbursement(ReturnService $service): void
    {
        abort_unless(auth()->user()->can('purchases.return') && auth()->user()->can('accounting.treasury.manage'), 403);
        $validated = $this->validate([
            'reimbursementReturnId' => ['required', 'integer', Rule::exists('purchase_returns', 'id')->where('purchase_invoice_id', $this->invoiceId)],
            'reimbursementAmount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'reimbursementTreasuryAmount' => ['nullable', 'numeric', 'gt:0', 'decimal:0,4'],
            'reimbursementReference' => ['required', 'string', 'min:4', 'max:255'],
            'reimbursementMethod' => ['required', Rule::in(['cash', 'bank_transfer', 'wallet', 'sham_cash'])],
            'reimbursementConfirmed' => ['accepted'],
            'reimbursementKey' => ['required', 'uuid'],
            'treasuryAccountId' => ['required', 'integer', 'exists:treasury_accounts,id'],
            'paymentDate' => ['required', 'date'],
        ]);
        try {
            $service->reimbursePurchaseReturn(PurchaseReturn::query()->findOrFail($validated['reimbursementReturnId']), TreasuryAccount::query()->findOrFail($validated['treasuryAccountId']),
                $validated['reimbursementAmount'], PaymentMethod::from($validated['reimbursementMethod']), auth()->user(), $validated['paymentDate'], $validated['reimbursementReference'], $validated['reimbursementKey'], true, $validated['reimbursementTreasuryAmount'] ?: null);
            $this->reset(['reimbursementAmount', 'reimbursementTreasuryAmount', 'reimbursementReference', 'reimbursementConfirmed']);
            $this->reimbursementKey = (string) Str::uuid();
            $this->dispatch('kok-toast', type: 'success', message: 'تم توثيق تعويض المورد وقبضه الفعلي في الخزينة.');
        } catch (DomainException $exception) {
            $this->addError('reimbursementAmount', UserFacingMessage::fromException($exception));
        }
    }

    public function cancelInvoice(PurchaseInvoiceService $service): void
    {
        abort_unless(auth()->user()->can('purchases.create'), 403);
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

    public function delete(PurchaseInvoiceService $service): void
    {
        abort_unless(auth()->user()->can('purchases.create'), 403);

        try {
            $service->delete($this->invoice(), auth()->user());
            session()->flash('success', 'تم حذف فاتورة الشراء نهائياً.');
            $this->redirectRoute('admin.purchases.index', navigate: true);
        } catch (DomainException $exception) {
            $this->addError('invoice', UserFacingMessage::fromException($exception));
        }
    }

    public function archive(PurchaseInvoiceService $service): void
    {
        abort_unless(auth()->user()->can('purchases.create'), 403);

        try {
            $service->archive($this->invoice(), auth()->user());
            $this->dispatch('kok-toast', type: 'success', message: 'تمت أرشفة فاتورة الشراء.');
        } catch (DomainException $exception) {
            $this->addError('invoice', UserFacingMessage::fromException($exception));
        }
    }

    public function render(InvoicePresentationService $presentation, PurchaseInvoiceAccountingService $accounting, PaymentService $payments): View
    {
        $invoice = $this->invoice()->load([
            'supplier:id,name,phone,email,status', 'warehouse:id,name', 'creator:id,name', 'postedBy:id,name',
            'items.variant:id,product_id,sku,track_inventory', 'payments.creator:id,name', 'payments.settlementPayment.treasuryAccount', 'returns.items',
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
        $accountingOverview = $accounting->overview($invoice, auth()->user());
        $paymentAllocations = $accountingOverview['payable'] === null
            ? collect()
            : PaymentAllocation::query()->with(['payment.operationalPayment.creator', 'journalEntry'])
                ->where('open_item_id', $accountingOverview['payable']->id)
                ->orderBy('allocated_on')
                ->orderBy('id')
                ->get();

        return view('livewire.admin.purchase-invoices.show', [
            'invoice' => $invoice,
            'methods' => array_values(array_filter(PaymentMethod::cases(), fn (PaymentMethod $method): bool => $method !== PaymentMethod::Credit)),
            'treasuryAccounts' => $treasuryAccounts,
            'paymentRatePreview' => $paymentRatePreview,
            'paymentAllocations' => $paymentAllocations,
            'documentPresentation' => $presentation->dataForPurchase($invoice),
            'accountingOverview' => $accountingOverview,
        ])
            ->layout('layouts.app', ['title' => $invoice->invoice_number]);
    }

    private function invoice(): PurchaseInvoice
    {
        return PurchaseInvoice::query()->findOrFail($this->invoiceId);
    }
}
