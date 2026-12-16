<?php

namespace App\Livewire\Admin\Delivery;

use App\Enums\FundOwnership;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Models\BackgroundTask;
use App\Models\Courier;
use App\Models\DeliveryBatch;
use App\Models\ExpenseCategory;
use App\Models\TreasuryAccount;
use App\Services\DeliveryOperationsService;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Component;

class BatchShow extends Component
{
    public DeliveryBatch $batch;

    public string $destinationId = '';

    public string $amount = '';

    public string $reference = '';

    public string $denomination = '';

    public string $settlementKey = '';

    public string $reassignCourierId = '';

    public string $reassignReason = '';

    public string $adjustmentKind = '';

    public string $adjustmentAmount = '';

    public string $adjustmentCurrency = '';

    public string $adjustmentDenomination = '';

    public string $adjustmentCategoryId = '';

    public string $adjustmentReason = '';

    public string $adjustmentKey = '';

    /** @var array<int, string> */
    public array $reviewNotes = [];

    public string $rescheduledFor = '';

    /** @var array<int, string> */
    public array $parcelConditions = [];

    /** @var array<int, string> */
    public array $parcelNotes = [];

    public function mount(DeliveryBatch $batch): void
    {
        $this->batch = $batch;
        $this->settlementKey = (string) Str::uuid();
        $this->adjustmentKey = (string) Str::uuid();
    }

    public function dispatchBatch(DeliveryOperationsService $operations): void
    {
        abort_unless(auth()->user()->can('delivery.dispatch'), 403);
        try {
            $this->batch = $operations->dispatch($this->batch, auth()->user());
            $this->dispatch('kok-toast', type: 'success', message: 'خرجت دفعة التوصيل للمندوب.');
        } catch (DomainException $exception) {
            $this->addError('delivery', UserFacingMessage::fromException($exception));
        }
    }

    public function confirm(int $assignmentId, DeliveryOperationsService $operations): void
    {
        abort_unless(auth()->user()->can('delivery.confirm'), 403);
        try {
            $assignment = $this->batch->assignments()->findOrFail($assignmentId);
            $operations->confirmReport($assignment, auth()->user());
            $this->dispatch('kok-toast', type: 'success', message: 'تم اعتماد نتيجة التوصيل وآثارها المالية عند الاقتضاء.');
        } catch (DomainException $exception) {
            $this->addError('delivery', UserFacingMessage::fromException($exception));
        }
    }

    public function settle(DeliveryOperationsService $operations): void
    {
        abort_unless(auth()->user()->can('delivery.settle'), 403);
        $data = $this->validate([
            'destinationId' => ['required', 'integer', 'exists:treasury_accounts,id'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'reference' => ['required', 'string', 'min:4', 'max:255'],
            'denomination' => ['nullable', 'in:new,old'],
            'settlementKey' => ['required', 'uuid'],
        ]);
        try {
            $operations->settle($this->batch, TreasuryAccount::query()->findOrFail($data['destinationId']), $data['amount'], auth()->user(), $data['settlementKey'], $data['reference'], $data['denomination'] ? SypDenomination::from($data['denomination']) : null);
            $this->reset('destinationId', 'amount', 'reference', 'denomination');
            $this->settlementKey = (string) Str::uuid();
            $this->dispatch('kok-toast', type: 'success', message: 'تم تحويل العهدة وتسجيل التسوية دون إعادة تسجيل المبيعات.');
        } catch (DomainException $exception) {
            $this->addError('delivery', UserFacingMessage::fromException($exception));
        }
    }

    public function reassign(int $assignmentId, DeliveryOperationsService $operations): void
    {
        abort_unless(auth()->user()->can('delivery.dispatch'), 403);
        $data = $this->validate([
            'reassignCourierId' => ['required', 'integer', 'exists:couriers,id'],
            'reassignReason' => ['required', 'string', 'min:10', 'max:1000'],
            'rescheduledFor' => ['nullable', 'date', 'after:now'],
        ]);
        try {
            $assignment = $this->batch->assignments()->findOrFail($assignmentId);
            $newBatch = $operations->reassign($assignment, Courier::query()->findOrFail($data['reassignCourierId']), auth()->user(), $data['reassignReason'], $data['rescheduledFor'] ?: null);
            $this->redirectRoute('admin.delivery.batches.show', ['batch' => $newBatch], navigate: true);
        } catch (DomainException $exception) {
            $this->addError('delivery', UserFacingMessage::fromException($exception));
        }
    }

    public function inspectParcel(int $assignmentId, DeliveryOperationsService $operations): void
    {
        abort_unless(auth()->user()->can('delivery.confirm') && auth()->user()->can('orders.update'), 403);
        $validated = $this->validate([
            'parcelConditions.'.$assignmentId => ['required', 'in:sellable,quarantined,damaged'],
            'parcelNotes.'.$assignmentId => ['required', 'string', 'min:10', 'max:1000'],
        ]);
        try {
            $assignment = $this->batch->assignments()->findOrFail($assignmentId);
            $operations->inspectReturnedParcel($assignment, auth()->user(), $validated['parcelConditions'][$assignmentId], $validated['parcelNotes'][$assignmentId]);
            unset($this->parcelConditions[$assignmentId], $this->parcelNotes[$assignmentId]);
            $this->dispatch('kok-toast', type: 'success', message: 'تم توثيق استلام الطرد وفحصه وتطبيق أثر المخزون عند الاقتضاء.');
        } catch (DomainException $exception) {
            $this->addError('delivery', UserFacingMessage::fromException($exception));
        }
    }

    public function recordAdjustment(DeliveryOperationsService $operations): void
    {
        abort_unless(auth()->user()->can('delivery.settle'), 403);
        $data = $this->validate([
            'adjustmentKind' => ['required', 'in:fee,shortage,overcollection'],
            'adjustmentAmount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'adjustmentCurrency' => ['required', 'in:USD,SYP'],
            'adjustmentDenomination' => ['nullable', 'in:new,old'],
            'adjustmentCategoryId' => ['nullable', 'integer', 'exists:expense_categories,id'],
            'adjustmentReason' => ['required', 'string', 'min:10', 'max:1000'],
            'adjustmentKey' => ['required', 'uuid'],
        ]);
        try {
            $operations->recordFinancialAdjustment($this->batch, auth()->user(), $data['adjustmentKind'], $data['adjustmentAmount'], $data['adjustmentCurrency'],
                $data['adjustmentDenomination'] ? SypDenomination::from($data['adjustmentDenomination']) : null,
                $data['adjustmentReason'], $data['adjustmentKey'],
                $data['adjustmentCategoryId'] ? ExpenseCategory::query()->findOrFail($data['adjustmentCategoryId']) : null);
            $this->reset('adjustmentKind', 'adjustmentAmount', 'adjustmentCurrency', 'adjustmentDenomination', 'adjustmentCategoryId', 'adjustmentReason');
            $this->adjustmentKey = (string) Str::uuid();
            $this->dispatch('kok-toast', type: 'success', message: 'سُجل أجر المندوب أو فرق التحصيل للمراجعة؛ لم تُجرَ حركة مالية بعد.');
        } catch (DomainException $exception) {
            $this->addError('delivery', UserFacingMessage::fromException($exception));
        }
    }

    public function reviewAdjustment(int $adjustmentId, string $decision, DeliveryOperationsService $operations): void
    {
        abort_unless(auth()->user()->can('delivery.settle'), 403);
        $data = $this->validate(['reviewNotes.'.$adjustmentId => ['required', 'string', 'min:10', 'max:1000']]);
        try {
            $adjustment = $this->batch->financialAdjustments()->findOrFail($adjustmentId);
            $operations->reviewFinancialAdjustment($adjustment, auth()->user(), $decision, $data['reviewNotes'][$adjustmentId]);
            unset($this->reviewNotes[$adjustmentId]);
            $this->dispatch('kok-toast', type: 'success', message: 'حُفظ قرار المراجعة وآثاره المالية المصرح بها.');
        } catch (DomainException $exception) {
            $this->addError('delivery', UserFacingMessage::fromException($exception));
        }
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->can('delivery.dispatch'), 403);

        $this->batch->load(['courier.treasuryAccounts', 'assignments.order.items', 'assignments.order.salesInvoice.payments.settlementPayment.treasuryAccount', 'settlements', 'financialAdjustments.expense']);
        $expected = [];
        $confirmed = [];
        foreach ($this->batch->assignments as $assignment) {
            $order = $assignment->order;
            if ($order->payment_method?->value !== 'cash_on_delivery') {
                continue;
            }
            $currency = $order->currency;
            $expected[$currency] = bcadd($expected[$currency] ?? '0', (string) $order->grand_total, 4);
            if ($assignment->status === 'confirmed') {
                foreach ($order->salesInvoice?->payments ?? [] as $payment) {
                    if ($payment->method?->value === 'cash_on_delivery'
                        && $payment->settlementPayment?->treasuryAccount?->type === TreasuryAccountType::Courier) {
                        $confirmed[$currency] = bcadd($confirmed[$currency] ?? '0', (string) ($payment->settlementPayment?->normalized_amount ?? '0'), 4);
                    }
                }
            }
        }
        $settled = [];
        foreach ($this->batch->settlements as $settlement) {
            $settled[$settlement->currency_code] = bcadd($settled[$settlement->currency_code] ?? '0', (string) $settlement->normalized_amount, 4);
        }

        return view('livewire.admin.delivery.batch-show', [
            'expected' => $expected, 'confirmed' => $confirmed, 'settled' => $settled,
            'manifestTasks' => BackgroundTask::query()->where('user_id', auth()->id())->where('kind', 'delivery_manifest')->where('parameters->batch_id', $this->batch->id)->latest('id')->limit(5)->get(),
            'destinations' => TreasuryAccount::query()->where('is_active', true)->where('fund_ownership', FundOwnership::Platform)->where('type', '!=', TreasuryAccountType::Courier)->get(),
            'couriers' => Courier::query()->where('is_active', true)->orderBy('name')->get(),
            'expenseCategories' => ExpenseCategory::query()->where('is_active', true)->whereNotNull('ledger_account_id')->orderBy('name')->get(),
        ])->layout('layouts.app', ['title' => $this->batch->batch_number]);
    }
}
