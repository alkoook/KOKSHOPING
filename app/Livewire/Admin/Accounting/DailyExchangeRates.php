<?php

namespace App\Livewire\Admin\Accounting;

use App\Enums\SypDenomination;
use App\Models\ExchangeRate;
use App\Services\DailyExchangeRateService;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;

class DailyExchangeRates extends Component
{
    use WithPagination;

    public string $businessDate = '';

    public string $sypPerUsd = '';

    public string $denomination = 'new';

    public string $source = '';

    public string $correctionReason = '';

    public function mount(): void
    {
        abort_unless(auth()->user()?->can('accounting.exchange-rates.manage'), 403);
        $this->businessDate = now(config('app.business_timezone'))->toDateString();
    }

    public function updatedBusinessDate(): void
    {
        $this->resetPage();
    }

    public function save(): void
    {
        abort_unless(auth()->user()?->can('accounting.exchange-rates.manage'), 403);
        $data = $this->validate([
            'businessDate' => ['required', 'date_format:Y-m-d'],
            'sypPerUsd' => ['required', 'regex:/^\d{1,16}(?:\.\d{1,4})?$/'],
            'denomination' => ['required', 'in:old,new'],
            'source' => ['required', 'string', 'max:255'],
            'correctionReason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            app(DailyExchangeRateService::class)->record(
                $data['businessDate'], $data['sypPerUsd'], SypDenomination::from($data['denomination']),
                $data['source'], auth()->user(), $data['correctionReason'] ?: null,
            );
            $this->reset(['sypPerUsd', 'correctionReason']);
            $this->dispatch('kok-toast', type: 'success', message: 'حُفظ سعر الصرف المؤرخ دون تغيير المستندات السابقة.');
        } catch (DomainException $exception) {
            $this->addError('sypPerUsd', UserFacingMessage::fromException($exception));
        }
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->can('accounting.exchange-rates.manage'), 403);
        $date = $this->businessDate ?: now(config('app.business_timezone'))->toDateString();
        $effective = app(DailyExchangeRateService::class)->effectiveFor($date);

        return view('livewire.admin.accounting.daily-exchange-rates', [
            'effective' => $effective,
            'inherited' => $effective?->effective_on->toDateString() !== $date,
            'history' => ExchangeRate::query()->where('base_currency_code', 'USD')->where('quote_currency_code', 'SYP')
                ->where('rate_type', 'accounting')->with('createdBy:id,name')->latest('effective_on')->latest('id')->paginate(30),
        ])->layout('layouts.app', ['title' => 'أسعار الصرف اليومية']);
    }
}
