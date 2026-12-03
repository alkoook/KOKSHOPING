<?php

use Livewire\Component;

new class extends Component
{
    public function setMode(string $mode): void
    {
        validator(['mode' => $mode], ['mode' => ['required', 'in:system,light,dark']])->validate();

        if (auth()->check()) {
            auth()->user()->forceFill(['theme' => $mode])->save();
        }

        $this->dispatch('kokshopping:theme-mode-saved', mode: $mode);
    }
};
?>

<div class="store-theme-control" role="group" aria-label="مظهر المتجر" x-data="{ mode: window.KokTheme.getMode() }" x-on:kokshopping:theme-changed.window="mode = $event.detail.mode">
    @foreach(['system' => 'حسب الجهاز', 'light' => 'فاتح', 'dark' => 'داكن'] as $modeValue => $modeLabel)
        <button type="button" class="store-theme-option" aria-label="{{ $modeLabel }}" title="{{ $modeLabel }}" aria-pressed="false" x-bind:aria-pressed="mode === @js($modeValue)" x-bind:class="{ 'is-active': mode === @js($modeValue) }" x-on:click="mode = @js($modeValue); window.KokTheme.setMode(mode)" @auth wire:click="setMode(@js($modeValue))" @endauth>
            <x-storefront.icon :name="$modeValue === 'system' ? 'monitor' : ($modeValue === 'light' ? 'sun' : 'moon')" />
            <span class="sr-only">{{ $modeLabel }}</span>
        </button>
    @endforeach
</div>
