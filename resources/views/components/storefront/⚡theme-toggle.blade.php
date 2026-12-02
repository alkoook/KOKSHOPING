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

<div class="store-theme-control" x-data="{ open: false, mode: window.KokTheme.getMode(), theme: window.KokTheme.getTheme(), label(value) { return ({ system: 'حسب الجهاز', light: 'فاتح', dark: 'داكن' })[value] ?? 'المظهر' } }" x-on:kokshopping:theme-changed.window="mode = $event.detail.mode; theme = $event.detail.theme" x-on:keydown.escape.window="open = false" x-on:click.outside="open = false">
    <button type="button" class="store-icon-btn store-theme-trigger" aria-haspopup="menu" x-bind:aria-expanded="open" x-ref="trigger" aria-label="اختيار مظهر المتجر" title="المظهر" x-on:click="open = ! open; if (open) $nextTick(() => $refs.firstOption.focus())">
        <span class="store-theme-icon" x-bind:class="{ 'is-dark': theme === 'dark' }"><x-storefront.icon name="sun" /><x-storefront.icon name="moon" /></span>
        <span class="sr-only" x-text="'المظهر: ' + label(mode)"></span>
    </button>
    <div x-cloak x-show="open" x-transition:enter="transition-[opacity,transform] duration-150 ease-out" x-transition:enter-start="-translate-y-1 opacity-0" x-transition:enter-end="translate-y-0 opacity-100" x-transition:leave="transition-[opacity,transform] duration-100 ease-in" x-transition:leave-start="translate-y-0 opacity-100" x-transition:leave-end="-translate-y-1 opacity-0" class="store-theme-menu" role="menu" aria-label="مظهر المتجر" x-on:keydown.arrow-down.prevent="$focus.wrap().next()" x-on:keydown.arrow-up.prevent="$focus.wrap().previous()" x-on:keydown.escape.prevent="$refs.trigger.focus(); open = false">
        @foreach(['system' => 'حسب الجهاز', 'light' => 'فاتح', 'dark' => 'داكن'] as $modeValue => $modeLabel)
            <button @if($loop->first) x-ref="firstOption" @endif type="button" class="store-theme-option" role="menuitemradio" aria-checked="false" x-bind:aria-checked="mode === @js($modeValue)" x-on:click="mode = @js($modeValue); window.KokTheme.setMode(mode); open = false" @auth wire:click="setMode(@js($modeValue))" @endauth>
                <span>{{ $modeLabel }}</span>
                <x-storefront.icon name="check" />
            </button>
        @endforeach
    </div>
</div>
