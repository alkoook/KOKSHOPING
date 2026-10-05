<div class="admin-command" x-data="{ open: false, mobileOpen: false }" x-on:click.outside="open = false; mobileOpen = false" x-on:keydown.escape="open = false; mobileOpen = false" x-on:keydown.window="if (($event.metaKey || $event.ctrlKey) && $event.key.toLowerCase() === 'k') { $event.preventDefault(); mobileOpen = true; $nextTick(() => $refs.search.focus()) }">
    <button type="button" class="admin-icon-button admin-command-mobile-trigger md:hidden" x-on:click="mobileOpen = !mobileOpen; $nextTick(() => mobileOpen && $refs.search.focus())" aria-label="فتح البحث العام" x-bind:aria-expanded="mobileOpen"><x-admin.icon name="search" /></button>

    <div class="admin-command-field" x-bind:class="mobileOpen ? 'is-mobile-open' : ''">
        <x-admin.icon name="search" class="admin-command-icon" />
        <label class="sr-only" for="global-search">بحث عام</label>
        <input id="global-search" x-ref="search" type="search" wire:model.live.debounce.300ms="query" x-on:focus="open = true" x-on:input="open = true" class="admin-command-input" placeholder="ابحث في المنتجات والعملاء والفواتير…" autocomplete="off">
        <kbd>Ctrl K</kbd>
    </div>

    @if(mb_strlen($term) >= 2)
        <div x-show="open" x-transition class="admin-search-results overflow-y-auto" role="listbox" aria-label="نتائج البحث العام">
            <div class="admin-search-results-head"><span>نتائج البحث</span><small>{{ $products->count() + $customers->count() + $invoices->count() }} نتيجة</small></div>
            @if($products->isEmpty() && $customers->isEmpty() && $invoices->isEmpty())<p class="admin-search-empty">لا توجد نتائج مطابقة.</p>@endif
            @if($products->isNotEmpty())
                <p class="admin-search-group">المنتجات</p>
                @foreach($products as $product)<a href="{{ route('admin.products.edit', $product) }}" wire:navigate role="option"><span><strong>{{ $product->name }}</strong><small>منتج</small></span><code dir="ltr">{{ $product->sku_base }}</code></a>@endforeach
            @endif
            @if($customers->isNotEmpty())
                <p class="admin-search-group">العملاء</p>
                @foreach($customers as $customer)<a href="{{ route('admin.customers.show', $customer) }}" wire:navigate role="option"><span><strong>{{ $customer->name }}</strong><small>عميل</small></span><code dir="ltr">{{ $customer->phone }}</code></a>@endforeach
            @endif
            @if($invoices->isNotEmpty())
                <p class="admin-search-group">فواتير البيع</p>
                @foreach($invoices as $invoice)<a href="{{ route('admin.sales.show', $invoice) }}" wire:navigate role="option"><span><strong dir="ltr">{{ $invoice->invoice_number }}</strong><small>فاتورة بيع</small></span><code dir="ltr">{{ number_format((float)$invoice->grand_total, 2) }} {{ $invoice->currency }}</code></a>@endforeach
            @endif
        </div>
    @endif
</div>
