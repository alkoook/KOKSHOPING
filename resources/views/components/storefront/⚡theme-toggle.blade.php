<?php

use Livewire\Component;

new class extends Component {};
?>

<div class="store-theme-control" role="group" aria-label="مظهر المتجر" x-data="{ mode: window.KokStoreTheme.getMode() }" x-on:kokshopping:store-theme-changed.window="mode = $event.detail.mode" x-bind:data-selected="mode">
    @foreach(['moonlight' => 'ضوء القمر', 'midnight' => 'سحر الليل', 'eclipse' => 'كسوف اللافندر'] as $modeValue => $modeLabel)
        <button type="button" class="store-theme-option" aria-label="{{ $modeLabel }}" title="{{ $modeLabel }}" aria-pressed="false" x-bind:aria-pressed="mode === @js($modeValue)" x-bind:class="{ 'is-active': mode === @js($modeValue) }" x-on:click="window.KokStoreTheme.setMode(@js($modeValue))">
            <x-storefront.icon :name="['moonlight' => 'sun', 'midnight' => 'moon', 'eclipse' => 'eclipse'][$modeValue]" />
            <span class="sr-only">{{ $modeLabel }}</span>
        </button>
    @endforeach
</div>
