<?php

namespace App\Livewire\Admin\Delivery;

use App\Enums\FundOwnership;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Models\DeliveryCompany;
use App\Models\DeliveryCompanyCollection;
use App\Models\ExpenseCategory;
use App\Models\ShippingMethod;
use App\Models\TreasuryAccount;
use App\Services\AuditService;
use App\Services\DeliveryCompanyReceivableService;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;

class Companies extends Component
{
    public string $companyName = '';

    public string $shippingMethodId = '';

    public string $companyId = '';

    public string $treasuryId = '';

    public string $amount = '';

    public string $denomination = '';

    public string $reference = '';

    public string $feeAmount = '';

    public string $feeCategoryId = '';

    public string $settlementKey = '';

    /** @var array<int, string> */
    public array $allocations = [];

    public function mount(): void
    {
        $this->settlementKey = (string) Str::uuid();
    }

    public function saveCompany(AuditService $audit): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);
        $data = $this->validate([
            'companyName' => ['required', 'string', 'min:2', 'max:120'],
            'shippingMethodId' => ['required', 'integer', Rule::exists('shipping_methods', 'id')],
        ]);
        try {
            DB::transaction(function () use ($audit, $data): void {
                $method = ShippingMethod::query()->lockForUpdate()->findOrFail((int) $data['shippingMethodId']);
                $company = DeliveryCompany::query()->firstOrCreate(['name' => trim($data['companyName'])], ['is_active' => true]);
                if ($method->delivery_company_id !== null && $method->delivery_company_id !== $company->id) {
                    throw new DomainException('طريقة الشحن مرتبطة بشركة أخرى؛ راجع طلباتها قبل تغييرها.');
                }
                $method->update(['delivery_company_id' => $company->id]);
                $audit->record('delivery_company.shipping_method_linked', $method, auth()->user(),
                    newValues: ['delivery_company_id' => $company->id], request: request());
                $this->companyId = (string) $company->id;
            }, attempts: 3);
            $this->reset('companyName', 'shippingMethodId');
            $this->dispatch('kok-toast', type: 'success', message: 'تم ربط طريقة الشحن بشركة التوصيل دون إنشاء عهدة مندوب.');
        } catch (DomainException $exception) {
            $this->addError('company', UserFacingMessage::fromException($exception));
        }
    }

    public function settle(DeliveryCompanyReceivableService $service): void
    {
        abort_unless(auth()->user()->can('delivery.settle') && auth()->user()->can('accounting.treasury.manage'), 403);
        $data = $this->validate([
            'companyId' => ['required', 'integer', Rule::exists('delivery_companies', 'id')],
            'treasuryId' => ['required', 'integer', Rule::exists('treasury_accounts', 'id')],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'denomination' => ['nullable', Rule::in(['new', 'old'])],
            'reference' => ['required', 'string', 'min:4', 'max:255'],
            'feeAmount' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            'feeCategoryId' => ['nullable', 'integer', Rule::exists('expense_categories', 'id')],
            'settlementKey' => ['required', 'uuid'],
            'allocations' => ['required', 'array', 'min:1'],
            'allocations.*' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
        ]);
        $amounts = array_filter($data['allocations'], fn ($value): bool => $value !== null && bccomp((string) $value, '0', 4) > 0);
        try {
            $service->settle(DeliveryCompany::query()->findOrFail((int) $data['companyId']),
                TreasuryAccount::query()->findOrFail((int) $data['treasuryId']), (string) $data['amount'],
                $data['denomination'] === '' ? null : SypDenomination::from($data['denomination']),
                $amounts, $data['reference'], auth()->user(), $data['settlementKey'],
                $data['feeCategoryId'] ? ExpenseCategory::query()->findOrFail((int) $data['feeCategoryId']) : null,
                $data['feeAmount'] ?: null);
            $this->reset('treasuryId', 'amount', 'denomination', 'reference', 'allocations', 'feeAmount', 'feeCategoryId');
            $this->settlementKey = (string) Str::uuid();
            $this->dispatch('kok-toast', type: 'success', message: 'سُجل المبلغ المستلم فعلياً وسُويت الذمم المختارة.');
        } catch (DomainException $exception) {
            $this->addError('settlement', UserFacingMessage::fromException($exception));
        }
    }

    public function render(): View
    {
        abort_unless(auth()->user()->can('delivery.settle') || auth()->user()->can('settings.manage'), 403);
        $companies = DeliveryCompany::query()->orderBy('name')->get();
        $collections = $this->companyId === '' ? collect() : DeliveryCompanyCollection::query()
            ->with(['order', 'companyOpenItem'])->where('delivery_company_id', (int) $this->companyId)
            ->whereHas('companyOpenItem', fn ($query) => $query->whereIn('status', ['open', 'partially_settled']))
            ->orderBy('id')->get();
        $balances = [];
        foreach ($collections as $collection) {
            $currency = $collection->currency_code;
            $balances[$currency] = bcadd($balances[$currency] ?? '0.0000', (string) $collection->companyOpenItem->outstanding_amount, 4);
        }

        return view('livewire.admin.delivery.companies', [
            'companies' => $companies,
            'methods' => ShippingMethod::query()->with('deliveryCompany')->orderBy('name')->get(),
            'treasuries' => TreasuryAccount::query()->where('is_active', true)
                ->where('fund_ownership', FundOwnership::Platform->value)
                ->where('type', '!=', TreasuryAccountType::Courier->value)->orderBy('name')->get(),
            'feeCategories' => ExpenseCategory::query()->where('is_active', true)->whereNotNull('ledger_account_id')->orderBy('name')->get(),
            'collections' => $collections,
            'balances' => $balances,
            'settlements' => $this->companyId === '' ? collect() : DeliveryCompany::query()->find((int) $this->companyId)?->settlements()->with('treasuryMovement')->latest()->limit(20)->get() ?? collect(),
        ]);
    }
}
