<div class="relative hidden w-full max-w-xl lg:block" x-data="{ open: false }" x-on:click.outside="open = false">
    <label class="sr-only" for="global-search">بحث عام</label>
    <input id="global-search" type="search" wire:model.live.debounce.300ms="query" x-on:focus="open = true" x-on:input="open = true" class="kok-input h-10 min-h-10" placeholder="بحث سريع: منتج، عميل، فاتورة…" autocomplete="off">
    @if(mb_strlen($term) >= 2)
        <div x-show="open" x-transition.opacity class="absolute inset-x-0 top-full z-50 mt-2 max-h-[70vh] overflow-y-auto rounded-xl border bg-[var(--kok-surface)] p-2 shadow-2xl">
            @if($products->isEmpty() && $customers->isEmpty() && $invoices->isEmpty())<p class="p-4 text-sm text-[var(--kok-muted)]">لا توجد نتائج مطابقة.</p>@endif
            @if($products->isNotEmpty())<p class="px-3 py-2 text-[.65rem] font-bold text-[var(--kok-muted)]">المنتجات</p>@foreach($products as $product)<a href="{{ route('admin.products.edit', $product) }}" wire:navigate class="flex justify-between rounded-lg px-3 py-2 text-sm hover:bg-[var(--kok-surface-muted)]"><strong>{{ $product->name }}</strong><span dir="ltr" class="text-[var(--kok-muted)]">{{ $product->sku_base }}</span></a>@endforeach @endif
            @if($customers->isNotEmpty())<p class="mt-2 border-t px-3 py-2 text-[.65rem] font-bold text-[var(--kok-muted)]">العملاء</p>@foreach($customers as $customer)<a href="{{ route('admin.customers.show', $customer) }}" wire:navigate class="flex justify-between rounded-lg px-3 py-2 text-sm hover:bg-[var(--kok-surface-muted)]"><strong>{{ $customer->name }}</strong><span dir="ltr" class="text-[var(--kok-muted)]">{{ $customer->phone }}</span></a>@endforeach @endif
            @if($invoices->isNotEmpty())<p class="mt-2 border-t px-3 py-2 text-[.65rem] font-bold text-[var(--kok-muted)]">فواتير البيع</p>@foreach($invoices as $invoice)<a href="{{ route('admin.sales.show', $invoice) }}" wire:navigate class="flex justify-between rounded-lg px-3 py-2 text-sm hover:bg-[var(--kok-surface-muted)]"><strong dir="ltr">{{ $invoice->invoice_number }}</strong><span dir="ltr">{{ number_format((float)$invoice->grand_total, 2) }} {{ $invoice->currency }}</span></a>@endforeach @endif
        </div>
    @endif
</div>
