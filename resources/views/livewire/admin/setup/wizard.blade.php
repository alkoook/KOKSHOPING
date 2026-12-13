<div dir="rtl" class="mx-auto max-w-5xl space-y-6 p-1 sm:p-2">
    <x-page-header :title="__('setup.wizard_title')" :description="__('setup.wizard_description')" />
    <nav aria-label="{{ __('setup.wizard_title') }}" class="kok-card overflow-x-auto p-3">
        <ol class="flex min-w-max items-center gap-2 text-sm sm:min-w-0 sm:flex-wrap">
            @foreach(__('setup.steps') as $number => $title)
                <li wire:key="setup-step-{{ $number }}" class="rounded-lg px-3 py-2 {{ $step === $number ? 'bg-[var(--kok-surface-2)] text-[var(--kok-text)] font-bold' : 'text-[var(--kok-muted)]' }}" @if($step === $number) aria-current="step" @endif>
                    {{ $number }}. {{ $title }}
                </li>
            @endforeach
        </ol>
    </nav>

    @if($step === 1)
        <section class="kok-card space-y-4 p-5 sm:p-7">
            <h2 class="text-lg font-bold">{{ __('setup.steps.1') }}</h2>
            <p class="text-sm text-[var(--kok-muted)]">{{ __('setup.help.standard') }}</p>
            <label class="flex items-start gap-3 text-sm"><input type="checkbox" wire:model="confirmStandard" class="mt-1"> <span>{{ __('setup.confirm.standard') }}</span></label>
            @error('confirmStandard')<p role="alert" class="text-sm text-red-700 dark:text-red-300">{{ $message }}</p>@enderror
            @error('standard')<p role="alert" class="text-sm text-red-700 dark:text-red-300">{{ $message }}</p>@enderror
            <button type="button" wire:click="initializeStandard" wire:loading.attr="disabled" class="kok-btn kok-btn-primary">{{ __('setup.actions.initialize') }}</button>
        </section>
    @elseif($step === 2)
        <form wire:submit="saveCurrency" class="kok-card grid gap-5 p-5 sm:p-7">
            <h2 class="text-lg font-bold">{{ __('setup.steps.2') }}</h2>
            <p class="text-sm text-[var(--kok-muted)]">{{ __('setup.help.currency') }}</p>
            <label class="kok-field"><span class="kok-label">{{ __('setup.fields.currency') }}</span><select wire:model="functionalCurrencyCode" class="kok-input" required><option value="">{{ __('setup.fields.currency') }}</option>@foreach($currencies->where('is_active', true) as $currency)<option value="{{ $currency->code }}">{{ $currency->name }} ({{ $currency->code }})</option>@endforeach</select></label>
            @error('functionalCurrencyCode')<p role="alert" class="text-sm text-red-700 dark:text-red-300">{{ $message }}</p>@enderror
            <label class="flex items-start gap-3 text-sm"><input type="checkbox" wire:model="confirmCurrency" class="mt-1"> <span>{{ __('setup.confirm.currency') }}</span></label>
            @error('confirmCurrency')<p role="alert" class="text-sm text-red-700 dark:text-red-300">{{ $message }}</p>@enderror
            <button class="kok-btn kok-btn-primary justify-self-start" wire:loading.attr="disabled">{{ __('setup.actions.currency') }}</button>
        </form>
    @elseif($step === 3)
        <form wire:submit="savePeriod" class="kok-card grid gap-5 p-5 sm:grid-cols-2 sm:p-7">
            <div class="sm:col-span-2"><h2 class="text-lg font-bold">{{ __('setup.steps.3') }}</h2><p class="text-sm text-[var(--kok-muted)]">{{ __('setup.help.period') }}</p></div>
            @if($openPeriods->isNotEmpty())
                <label class="kok-field sm:col-span-2"><span class="kok-label">{{ __('setup.fields.existing_period') }}</span><select wire:model.live="existingPeriodId" class="kok-input"><option value="">{{ __('setup.fields.create_period') }}</option>@foreach($openPeriods as $period)<option wire:key="open-period-{{ $period->id }}" value="{{ $period->id }}">{{ $period->name }} ({{ $period->starts_on->format('Y-m-d') }} — {{ $period->ends_on->format('Y-m-d') }})</option>@endforeach</select></label>
            @endif
            @error('existingPeriodId')<p role="alert" class="text-sm text-red-700 dark:text-red-300 sm:col-span-2">{{ $message }}</p>@enderror
            @if(blank($existingPeriodId))
                <label class="kok-field sm:col-span-2"><span class="kok-label">{{ __('setup.fields.period_name') }}</span><input wire:model="periodName" class="kok-input" required></label>
                <label class="kok-field"><span class="kok-label">{{ __('setup.fields.starts_on') }}</span><input type="date" wire:model="periodStartsOn" class="kok-input" required></label>
                <label class="kok-field"><span class="kok-label">{{ __('setup.fields.ends_on') }}</span><input type="date" wire:model="periodEndsOn" class="kok-input" required></label>
            @endif
            @error('periodName')<p role="alert" class="text-sm text-red-700 dark:text-red-300 sm:col-span-2">{{ $message }}</p>@enderror
            @error('periodStartsOn')<p role="alert" class="text-sm text-red-700 dark:text-red-300 sm:col-span-2">{{ $message }}</p>@enderror
            @error('periodEndsOn')<p role="alert" class="text-sm text-red-700 dark:text-red-300 sm:col-span-2">{{ $message }}</p>@enderror
            <label class="flex items-start gap-3 text-sm sm:col-span-2"><input type="checkbox" wire:model="confirmPeriod" class="mt-1"> <span>{{ __('setup.confirm.period') }}</span></label>
            @error('confirmPeriod')<p role="alert" class="text-sm text-red-700 dark:text-red-300 sm:col-span-2">{{ $message }}</p>@enderror
            <button class="kok-btn kok-btn-primary justify-self-start" wire:loading.attr="disabled">{{ __('setup.actions.period') }}</button>
        </form>
    @elseif($step === 4)
        <form wire:submit="enableTreasury" class="kok-card grid gap-5 p-5 sm:grid-cols-2 sm:p-7">
            <div class="sm:col-span-2"><h2 class="text-lg font-bold">{{ __('setup.steps.4') }}</h2><p class="text-sm text-[var(--kok-muted)]">{{ __('setup.help.treasury') }}</p></div>
            <label class="kok-field"><span class="kok-label">{{ __('setup.fields.treasury_currency') }}</span><select wire:model="treasuryCurrency" class="kok-input" required><option value="">{{ __('setup.fields.treasury_currency') }}</option>@foreach($currencies as $currency)<option value="{{ $currency->code }}">{{ $currency->name }} ({{ $currency->code }})</option>@endforeach</select></label>
            <label class="kok-field"><span class="kok-label">{{ __('setup.fields.treasury_type') }}</span><select wire:model="treasuryType" class="kok-input" required><option value="">{{ __('setup.fields.treasury_type') }}</option>@foreach(__('setup.types') as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></label>
            <label class="kok-field sm:col-span-2"><span class="kok-label">{{ __('setup.fields.existing_treasury') }}</span><select wire:model="existingTreasuryId" class="kok-input"><option value="">{{ __('setup.fields.existing_treasury') }}</option>@foreach($treasuries as $account)<option value="{{ $account->id }}">{{ $account->name }} — {{ $account->currency_code }}</option>@endforeach</select></label>
            @error('existingTreasuryId')<p role="alert" class="text-sm text-red-700 dark:text-red-300 sm:col-span-2">{{ $message }}</p>@enderror
            @error('treasuryCurrency')<p role="alert" class="text-sm text-red-700 dark:text-red-300 sm:col-span-2">{{ $message }}</p>@enderror
            @error('treasuryType')<p role="alert" class="text-sm text-red-700 dark:text-red-300 sm:col-span-2">{{ $message }}</p>@enderror
            <label class="flex items-start gap-3 text-sm sm:col-span-2"><input type="checkbox" wire:model="confirmTreasury" class="mt-1"> <span>{{ __('setup.confirm.treasury') }}</span></label>
            @error('confirmTreasury')<p role="alert" class="text-sm text-red-700 dark:text-red-300 sm:col-span-2">{{ $message }}</p>@enderror
            <button class="kok-btn kok-btn-primary justify-self-start" wire:loading.attr="disabled">{{ __('setup.actions.treasury') }}</button>
        </form>
    @elseif($step === 5)
        <form wire:submit="saveOpening" class="kok-card grid gap-5 p-5 sm:grid-cols-2 sm:p-7">
            <div class="sm:col-span-2"><h2 class="text-lg font-bold">{{ __('setup.steps.5') }}</h2><p class="text-sm text-[var(--kok-muted)]">{{ __('setup.help.opening') }}</p></div>
            <label class="kok-field"><span class="kok-label">{{ __('setup.fields.opening_treasury') }}</span><select wire:model="openingTreasuryId" class="kok-input"><option value="">{{ __('setup.fields.opening_treasury') }}</option>@foreach($treasuries as $account)<option value="{{ $account->id }}">{{ $account->name }} — {{ $account->currency_code }}</option>@endforeach</select></label>
            <label class="kok-field"><span class="kok-label">{{ __('setup.fields.opening_offset') }}</span><select wire:model="openingOffsetAccountId" class="kok-input"><option value="">{{ __('setup.fields.opening_offset') }}</option>@foreach($offsetAccounts as $account)<option value="{{ $account->id }}">{{ $account->code }} — {{ $account->name }}</option>@endforeach</select></label>
            <label class="kok-field"><span class="kok-label">{{ __('setup.fields.opening_amount') }}</span><input wire:model="openingAmount" inputmode="decimal" dir="ltr" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">{{ __('setup.fields.opening_date') }}</span><input type="date" wire:model="openingDate" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">{{ __('setup.fields.opening_denomination') }}</span><select wire:model="openingDenomination" class="kok-input"><option value="">{{ __('setup.fields.opening_denomination') }}</option>@foreach(__('setup.denominations') as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></label>
            <label class="kok-field"><span class="kok-label">{{ __('setup.fields.opening_rate') }}</span><select wire:model="openingExchangeRateId" class="kok-input"><option value="">{{ __('setup.fields.opening_rate') }}</option>@foreach($rates as $rate)<option value="{{ $rate->id }}">{{ $rate->base_currency_code }} → {{ $rate->quote_currency_code }} · {{ $rate->effective_on->format('Y-m-d') }}</option>@endforeach</select></label>
            @error('openingAmount')<p role="alert" class="text-sm text-red-700 dark:text-red-300 sm:col-span-2">{{ $message }}</p>@enderror
            @foreach(['openingTreasuryId', 'openingOffsetAccountId', 'openingDate', 'openingDenomination', 'openingExchangeRateId'] as $field)@error($field)<p role="alert" class="text-sm text-red-700 dark:text-red-300 sm:col-span-2">{{ $message }}</p>@enderror@endforeach
            <label class="flex items-start gap-3 text-sm sm:col-span-2"><input type="checkbox" wire:model="confirmOpening" class="mt-1"> <span>{{ __('setup.confirm.opening') }}</span></label>
            @error('confirmOpening')<p role="alert" class="text-sm text-red-700 dark:text-red-300 sm:col-span-2">{{ $message }}</p>@enderror
            <div class="flex flex-wrap gap-3 sm:col-span-2"><button class="kok-btn kok-btn-primary" wire:loading.attr="disabled">{{ __('setup.actions.opening') }}</button><button type="button" wire:click="skipOpening" class="kok-btn kok-btn-secondary">{{ __('setup.actions.skip') }}</button></div>
        </form>
    @else
        <section class="kok-card space-y-4 p-5 sm:p-7"><h2 class="text-lg font-bold">{{ __('setup.help.complete') }}</h2><a href="{{ route('admin.setup.readiness') }}" wire:navigate class="kok-btn kok-btn-primary">{{ __('setup.actions.readiness') }}</a></section>
    @endif

    @if($step > 1 && $step < 6)<button type="button" wire:click="goBack" class="kok-btn kok-btn-secondary">{{ __('setup.actions.back') }}</button>@endif
</div>
