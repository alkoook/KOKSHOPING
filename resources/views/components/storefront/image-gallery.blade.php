@props(['images' => [], 'name', 'href' => null, 'initial' => 0, 'detail' => false])

<div @class(['store-image-gallery', 'is-detail' => $detail])
    x-data="{
        active: {{ (int) $initial }}, count: {{ count($images) }}, start: null, swiped: false, preview: false, saved: 0,
        select(index) { this.preview = false; this.active = (index + this.count) % this.count },
        step(direction) { if (this.count > 1) this.select(this.active + direction) },
        hover() { if (this.count > 1 && matchMedia('(hover: hover) and (pointer: fine)').matches) { this.saved = this.active; this.active = (this.active + 1) % this.count; this.preview = true } },
        leave() { if (this.preview) { this.active = this.saved; this.preview = false } },
        begin(event) { this.swiped = false; if (event.pointerType !== 'mouse') this.start = { x: event.clientX, y: event.clientY } },
        end(event) { if (!this.start) return; const dx = event.clientX - this.start.x; const dy = event.clientY - this.start.y; if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy)) { this.step(dx > 0 ? 1 : -1); this.swiped = true } this.start = null }
    }"
    x-on:keydown.arrow-left.prevent="step(1)" x-on:keydown.arrow-right.prevent="step(-1)">
    <div class="store-image-stage" x-on:pointerdown="begin($event)" x-on:pointerup="end($event)" x-on:pointercancel="start = null"
        @unless($detail) x-on:mouseenter="hover()" x-on:mouseleave="leave()" @endunless>
        @if($href)<a href="{{ $href }}" wire:navigate class="store-image-link" aria-label="عرض تفاصيل {{ $name }}" x-on:click.capture="if (swiped) { $event.preventDefault(); $event.stopImmediatePropagation(); swiped = false }">@endif
        @forelse($images as $image)
            <img class="store-gallery-artwork {{ $loop->index === (int) $initial ? 'is-selected' : '' }}"
                x-bind:class="{ 'is-selected': active === {{ $loop->index }} }"
                x-bind:aria-hidden="active !== {{ $loop->index }}"
                src="{{ $image['url'] }}" alt="{{ $image['alt'] ?: $name }}" draggable="false"
                loading="{{ $detail && $loop->index === (int) $initial ? 'eager' : 'lazy' }}" decoding="async">
        @empty
            <span class="store-gallery-empty"><x-storefront.icon name="image" /><span>الصورة قيد الإضافة</span></span>
        @endforelse
        @if($href)</a>@endif
        {{ $slot }}
    </div>
    @if(count($images) > 1)
        <div class="store-gallery-navigation" role="group" aria-label="صور {{ $name }}">
            <button type="button" x-on:click="step(-1)" aria-label="الصورة السابقة"><x-storefront.icon name="chevron" /></button>
            <span class="store-gallery-position" aria-live="polite" dir="ltr" x-text="(active + 1) + ' / ' + count">{{ (int) $initial + 1 }} / {{ count($images) }}</span>
            <button type="button" x-on:click="step(1)" aria-label="الصورة التالية"><x-storefront.icon name="chevron" /></button>
        </div>
        @if($detail)
            <div class="store-gallery-thumbnails" role="group" aria-label="اختيار صورة المنتج">
                @foreach($images as $image)
                    <button type="button" x-on:click="select({{ $loop->index }})" x-bind:aria-pressed="active === {{ $loop->index }}" aria-label="عرض صورة {{ $loop->iteration }}">
                        <img src="{{ $image['url'] }}" alt="" loading="lazy" decoding="async">
                    </button>
                @endforeach
            </div>
        @endif
    @endif
</div>
