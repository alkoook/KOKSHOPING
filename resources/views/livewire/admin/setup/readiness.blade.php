<div dir="rtl" class="mx-auto max-w-5xl space-y-6 p-1 sm:p-2">
    <x-page-header :title="__('setup.readiness_title')" :description="__('setup.readiness_description')" />
    <div class="kok-card flex flex-wrap items-center justify-between gap-4 p-5">
        <div class="space-y-1"><p class="font-bold">{{ __('setup.help.publishing') }}</p><p class="text-sm text-[var(--kok-muted)]">{{ __('setup.help.checkout') }}</p></div>
        <a href="{{ route('admin.setup.index') }}" wire:navigate class="kok-btn kok-btn-primary">{{ __('setup.wizard_title') }}</a>
    </div>
    <div class="kok-card space-y-3 p-5">
        <p class="text-sm text-[var(--kok-muted)]">{{ __('setup.help.standard_repair') }}</p>
        <label class="flex items-start gap-2 text-sm"><input type="checkbox" wire:model="confirmStandard" class="mt-1">{{ __('setup.confirm.standard') }}</label>
        @error('confirmStandard')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
        @error('standard')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
        <button type="button" wire:click="initializeMissingStandard" wire:loading.attr="disabled" class="kok-btn kok-btn-secondary">{{ __('setup.actions.initialize_missing') }}</button>
    </div>
    @foreach($items as $group => $entries)
        <section aria-labelledby="setup-group-{{ $group }}" class="space-y-3">
            <h2 id="setup-group-{{ $group }}" class="text-lg font-bold">{{ __('setup.groups.'.$group) }}</h2>
            @if($entries === [])
                <p class="kok-card p-5 text-sm text-[var(--kok-muted)]">{{ __('setup.help.empty') }}</p>
            @else
                <div class="grid gap-3 md:grid-cols-2">
                    @foreach($entries as $item)
                        <article wire:key="readiness-{{ $item['key'] }}" class="kok-card space-y-2 p-5">
                            <h3 class="font-bold">{{ $item['title'] }}</h3>
                            <p class="text-sm text-[var(--kok-muted)]">{{ $item['why'] }}</p>
                            <p class="text-sm"><strong>{{ __('setup.readiness_blocked_label') }}</strong> {{ $item['blocked'] }}</p>
                            @foreach($item['details'] ?? [] as $detail)<p class="text-sm text-[var(--kok-muted)]">{{ $detail }}</p>@endforeach
                            <a href="{{ $item['url'] }}" wire:navigate class="kok-btn kok-btn-secondary inline-flex">{{ __('setup.actions.fix') }}</a>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>
    @endforeach
</div>
