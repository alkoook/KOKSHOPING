<div class="store-shell store-tracking-page">
    @if($order === null)
        <div class="store-tracking-entry" data-store-reveal>
            <header><p class="store-kicker">من التأكيد حتى الوصول</p><h1>أين وصل طلبك؟</h1><p>أدخل رقم الطلب ورقم الهاتف نفسه المستخدم عند الشراء، وستظهر لك آخر حالة مسجلة.</p></header>
            <form wire:submit="track" class="store-tracking-form">
                <div class="store-tracking-form-head"><x-storefront.icon name="package" /><span>بيانات الطلب</span></div>
                <label class="store-field"><span>رقم الطلب</span><input wire:model="orderNumber" dir="ltr" class="store-input" placeholder="ORD-2026-…">@error('orderNumber')<small class="store-field-error">{{ $message }}</small>@enderror</label>
                <label class="store-field"><span>رقم الهاتف</span><input wire:model="phone" dir="ltr" class="store-input" placeholder="+963…">@error('phone')<small class="store-field-error">{{ $message }}</small>@enderror</label>
                @error('tracking')<p class="store-field-error">{{ $message }}</p>@enderror
                <button class="store-btn store-btn-primary" wire:loading.attr="disabled">عرض حالة الطلب <x-storefront.icon name="arrow" /></button>
                <p class="store-tracking-privacy"><x-storefront.icon name="shield" />لا نعرض بيانات الطلب إلا عند تطابق الرقم والهاتف.</p>
            </form>
        </div>
    @else
        <div class="store-order-page" @if($success) data-meta-pixel-purchase data-meta-order-number="{{ $order->order_number }}" data-meta-order-value="{{ $order->grand_total }}" data-meta-order-currency="{{ $order->currency }}" data-meta-order-content-ids="{{ $order->items->map(fn ($item) => $item->product_variant_id ?: $item->sku)->values()->toJson() }}" @endif>
            @if($success)
                <section class="store-success-hero" data-store-reveal>
                    <span class="store-success-mark"><x-storefront.icon name="check" /></span>
                    <div><p class="store-kicker">تم استلام طلبك</p><h1>شكرًا {{ $order->customer_name }}</h1><p>حجزنا الكميات المطلوبة، والدفعة بانتظار مراجعة فريق المتجر.</p><a href="{{ route('storefront.orders.track', ['token' => $order->tracking_token]) }}" wire:navigate class="store-text-link">متابعة حالة الطلب <x-storefront.icon name="arrow" /></a></div>
                    <span class="store-success-number" dir="ltr">{{ $order->order_number }}</span>
                </section>
            @endif

            <header class="store-order-header">
                <div><p class="store-kicker">رقم الطلب</p><h1 dir="ltr">{{ $order->order_number }}</h1><p>أُنشئ في {{ $order->created_at->format('Y-m-d H:i') }}</p></div>
                <div><span class="store-status-pill">{{ $order->status->label() }}</span><span>الدفع: {{ $order->payment_status->label() }}</span></div>
            </header>

            <div class="store-order-layout">
                <section class="store-order-progress">
                    <p class="store-kicker">تقدم الطلب</p><h2>الحالة الحالية</h2>
                    @php
                        $standardJourney = collect([
                            \App\Enums\OrderStatus::Pending,
                            \App\Enums\OrderStatus::Confirmed,
                            \App\Enums\OrderStatus::Processing,
                            \App\Enums\OrderStatus::Shipped,
                            \App\Enums\OrderStatus::Delivered,
                        ]);
                        $currentJourneyIndex = $standardJourney->search($order->status);
                        $journeyStatuses = $currentJourneyIndex === false
                            ? $order->statusHistory->sortBy('created_at')->pluck('to_status')->unique()
                            : $standardJourney;
                    @endphp
                    <ol>
                        @foreach($journeyStatuses as $journeyStatus)
                            @php
                                $journeyIndex = $standardJourney->search($journeyStatus);
                                $history = $order->statusHistory->first(fn ($item) => $item->to_status === $journeyStatus);
                                $isCurrent = $journeyStatus === $order->status;
                                $isFuture = $currentJourneyIndex !== false && $journeyIndex > $currentJourneyIndex;
                            @endphp
                            <li @class(['is-current' => $isCurrent, 'is-future' => $isFuture])>
                                <span>@if($isFuture){{ $loop->iteration }}@else<x-storefront.icon name="check" />@endif</span>
                                <div><strong>{{ $journeyStatus->label() }}</strong>@if($history)<time>{{ $history->created_at->format('Y-m-d H:i') }}</time>@elseif($isFuture)<small>الخطوة التالية</small>@endif</div>
                            </li>
                        @endforeach
                    </ol>
                </section>
                <aside class="store-order-summary">
                    <p class="store-kicker">المشتريات</p><h2>ملخص الطلب</h2>
                    <div class="store-checkout-items">@foreach($order->items as $item)<div><div><strong>{{ $item->product_name }}</strong>@if($item->attributes_snapshot)<small>{{ collect($item->attributes_snapshot)->pluck('value')->join('، ') }}</small>@endif</div><span dir="ltr">{{ $item->quantity }} × {{ number_format((float) $item->unit_price, 2) }}</span></div>@endforeach</div>
                    <div class="store-summary-total"><strong>الإجمالي</strong><x-storefront.price :amount="$order->grand_total" :currency="$order->currency" /></div>
                </aside>
            </div>

            <div class="store-order-details">
                <section><x-storefront.icon name="location" /><div><p class="store-kicker">التوصيل</p><h2>عنوان الاستلام</h2><div class="store-order-address"><strong>{{ $order->customer_name }}</strong><p>{{ $order->shipping_region }}، {{ $order->shipping_city }}، {{ $order->shipping_area }}</p><p>{{ $order->shipping_address }}</p>@if($order->shipping_landmark)<p>علامة قريبة: {{ $order->shipping_landmark }}</p>@endif</div></div></section>
                <section><x-storefront.icon name="phone" /><div><p class="store-kicker">Sham Cash</p><h2>{{ $order->payment_status->label() }}</h2><p class="store-order-address">{{ $shamCashInstructions }}</p></div></section>
            </div>
        </div>
    @endif
</div>
