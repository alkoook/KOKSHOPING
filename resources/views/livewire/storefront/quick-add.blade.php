<div @class(['store-quick-add mt-2' => $variant]) dir="rtl" @if(! $variant) hidden aria-hidden="true" @endif>
    @if($variant)
        <div class="store-quick-add-row">
            <div class="store-quick-add-stepper" role="group" aria-label="كمية {{ $variant->product->name }}">
                <button type="button" wire:click="decrement" wire:loading.attr="disabled" wire:target="decrement,increment,addSelected" @disabled($quantity <= 1) aria-label="تقليل الكمية">−</button>
                <output aria-live="polite" aria-label="الكمية المحددة">{{ $quantity }}</output>
                <button type="button" wire:click="increment" wire:loading.attr="disabled" wire:target="decrement,increment,addSelected" @disabled($quantity >= $maximum) aria-label="زيادة الكمية">+</button>
            </div>
            @if($total !== null && ($quantity > 1 || $inCart > 0))
                <div class="store-quick-add-total" aria-live="polite">
                    <span>{{ $inCart > 0 ? 'الإجمالي في السلة' : 'إجمالي المحدد' }}</span>
                    <strong dir="ltr">{{ number_format((float) $total, 2) }} {{ $currency }}</strong>
                </div>
            @endif
        </div>
        <button type="button" class="store-btn store-btn-primary w-full text-sm" wire:click="addSelected" wire:loading.attr="disabled" wire:target="decrement,increment,addSelected" @disabled($quantity > $maximum) aria-label="أضف {{ $variant->product->name }} إلى السلة">
            <x-storefront.icon name="cart" /><span>{{ $quantity > $maximum ? 'الكمية غير متاحة' : 'أضف إلى السلة' }}</span>
        </button>
    @endif
</div>
