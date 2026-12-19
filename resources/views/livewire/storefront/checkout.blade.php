<div class="store-shell store-checkout-page" data-meta-pixel-initiate-checkout>
    <header class="store-checkout-header"><div><h1>إتمام الطلب</h1><p>اختر التوصيل وأدخل بياناتك الأساسية، ثم حدّد طريقة الدفع.</p></div></header>
    @error('checkout')<div class="store-alert store-alert-danger" role="alert">{{ $message }}</div>@enderror
    @if($readinessBlockers !== [])<div class="store-alert store-alert-danger" role="alert">{{ __('setup.errors.checkout') }}</div>@endif
    @if($hasUnpricedItems)<div class="store-alert store-alert-danger" role="alert">أحد منتجات السلة غير مسعّر بعملة المتجر الحالية. احذفه قبل إتمام الطلب.</div>@endif
    <form id="store-checkout-form" wire:submit="submit" class="store-checkout-layout">
        <div class="store-checkout-form">
            <section class="store-checkout-section"><div class="store-checkout-number">1</div><div class="flex-1 space-y-5"><h2>بيانات العميل</h2><div class="grid gap-4 sm:grid-cols-2">
                <label class="store-field"><span>الاسم الثلاثي الكامل *</span><input wire:model="name" autocomplete="name" class="store-input" required>@error('name')<small class="store-field-error">{{ $message }}</small>@enderror</label>
                <label class="store-field"><span>رقم الموبايل *</span><input wire:model="phone" autocomplete="tel" inputmode="tel" dir="ltr" class="store-input" required>@error('phone')<small class="store-field-error">{{ $message }}</small>@enderror</label>
                <label class="store-field sm:col-span-2"><span>عنوان التوصيل التفصيلي *</span><textarea wire:model="address" autocomplete="street-address" rows="3" class="store-input resize-y" required></textarea>@error('address')<small class="store-field-error">{{ $message }}</small>@enderror</label>
                <label class="store-field sm:col-span-2"><span>ملاحظات على الطلب (اختياري)</span><textarea wire:model="customerNotes" rows="3" maxlength="1000" class="store-input resize-y" placeholder="تعليمات تساعدنا في التوصيل، إن وجدت"></textarea>@error('customerNotes')<small class="store-field-error">{{ $message }}</small>@enderror</label>
            </div></div></section>

            <section class="store-checkout-section"><div class="store-checkout-number">2</div><div class="flex-1 space-y-5"><div><h2>الشحن والتوصيل</h2><p>تتغير الرسوم بحسب المنطقة وعدد القطع والمنتجات المؤهلة.</p></div>
                @if($shippingMethods->isEmpty())<div class="store-alert store-alert-danger" role="alert">لا توجد طريقة شحن متاحة حالياً. يرجى التواصل مع المتجر.</div>@else
                <div class="grid gap-4 sm:grid-cols-2"><label class="store-field"><span>طريقة الشحن *</span><select wire:model.live="shippingMethodId" class="store-input" required><option value="">اختر طريقة الشحن</option>@foreach($shippingMethods as $method)<option value="{{ $method->id }}">{{ $method->name }}</option>@endforeach</select>@error('shippingMethodId')<small class="store-field-error">{{ $message }}</small>@enderror</label>
                    <label class="store-field"><span>منطقة التوصيل *</span><select wire:model.live="shippingAreaId" class="store-input" required @disabled(! $shippingMethodId)><option value="">اختر المنطقة</option>@foreach($shippingMethods->firstWhere('id', $shippingMethodId)?->areas ?? [] as $area)<option value="{{ $area->id }}">{{ $area->name }} — {{ number_format((float) $area->price, 2) }} {{ $totals['currency'] }}</option>@endforeach</select>@error('shippingAreaId')<small class="store-field-error">{{ $message }}</small>@enderror</label></div>
                @endif
            </div></section>

            <section class="store-checkout-section"><div class="store-checkout-number">3</div><div class="flex-1 space-y-5"><h2>طريقة الدفع</h2><div class="flex flex-wrap gap-4">
                @if($shamCashAvailable)<label class="inline-flex min-h-11 items-center gap-2"><input type="radio" wire:model.live="paymentMethod" value="sham_cash"><span>شام كاش</span></label>@endif
                @if($codAvailable)<label class="inline-flex min-h-11 items-center gap-2"><input type="radio" wire:model.live="paymentMethod" value="cash_on_delivery"><span>الدفع عند التسليم</span></label>@endif
                @if(! $shamCashAvailable && ! $codAvailable)<p role="alert" class="store-field-error">لا تتوفر طريقة دفع مهيأة حالياً. يرجى التواصل مع المتجر.</p>@endif
            </div>@error('paymentMethod')<small class="store-field-error">{{ $message }}</small>@enderror
                @if($paymentMethod === 'sham_cash')
                    @if(filled($shamCashDestination))<div class="store-payment-instructions"><p>حوّل إجمالي الطلب إلى</p><strong dir="ltr">{{ $shamCashDestination }}</strong><p>المبلغ المطلوب: <x-storefront.price :amount="$totals['grand_total']" :currency="$totals['currency']" /></p>@if($shamCashInstructions)<p>{{ $shamCashInstructions }}</p>@endif
                    @if($shamCashQrUrl)<div class="mt-4 flex flex-wrap items-center gap-4"><a href="{{ $shamCashQrUrl }}" target="_blank" rel="noopener" aria-label="تكبير رمز الدفع" class="block max-w-40"><img src="{{ $shamCashQrUrl }}" alt="رمز دفع شام كاش {{ $totals['currency'] }}" class="h-auto w-full object-contain" loading="lazy"></a><a href="{{ $shamCashQrUrl }}" download class="store-btn store-btn-secondary">حفظ رمز الدفع</a></div><p>عرض الرمز أو مسحه لا يؤكد الدفع؛ أرسل رقم العملية ليتم التحقق منه.</p>@endif</div>
                    <label class="store-field"><span>رقم العملية أو مرجع التحويل *</span><input wire:model="paymentReference" dir="ltr" class="store-input" autocomplete="off" required>@error('paymentReference')<small class="store-field-error">{{ $message }}</small>@enderror</label>
                    @else<div class="store-alert store-alert-danger">الدفع عبر شام كاش غير مهيأ حالياً.</div>@endif
                @elseif($paymentMethod === 'cash_on_delivery')<p>ادفع قيمة الطلب عند استلامه من شركة التوصيل.</p>@endif
            </div></section>
        </div>

        <aside class="store-order-summary store-checkout-summary sticky top-32"><h2>مراجعة الطلب</h2><div class="store-checkout-items">@foreach($items as $item)@php($product = $item['variant']->product)<div class="store-checkout-item"><a href="{{ route('storefront.products.show', $product) }}" wire:navigate class="store-checkout-item-media" aria-label="عرض {{ $product->name }}">@if($product->images->isNotEmpty())<img src="{{ \Illuminate\Support\Facades\Storage::disk($product->images->first()->disk)->url($product->images->first()->path) }}" alt="" loading="lazy" decoding="async">@else<x-storefront.icon name="image" />@endif</a><div class="store-checkout-item-copy"><strong>{{ $product->name }}</strong><small>× {{ $item['quantity'] }}</small></div><span dir="ltr">{{ number_format((float) $item['line_total'], 2) }}</span></div>@endforeach</div>
            <div class="store-checkout-items"><div><span>المنتجات</span><x-storefront.price :amount="$totals['subtotal']" :currency="$totals['currency']" /></div>@if(bccomp($totals['discount_total'], '0', 4) > 0)<div><span>خصم العروض</span><span dir="ltr">−{{ number_format((float) $totals['discount_total'], 2) }} {{ $totals['currency'] }}</span></div>@endif<div><span>الشحن</span><span>{{ $shippingFee === null ? 'اختر المنطقة' : ($shippingFee === '0.0000' ? 'مجاني' : number_format((float) $shippingFee, 2).' '.$totals['currency']) }}</span></div></div>
            <div class="store-summary-total"><strong>الإجمالي</strong><x-storefront.price :amount="$totals['grand_total']" :currency="$totals['currency']" size="large" /></div>
            <button type="submit" @disabled($shippingMethods->isEmpty() || $shippingFee === null || blank($paymentMethod) || $readinessBlockers !== []) class="store-btn store-btn-primary w-full" wire:loading.attr="disabled"><span wire:loading.remove wire:target="submit">تأكيد الطلب</span><span wire:loading wire:target="submit">جارٍ تأكيد الطلب…</span></button><p class="store-summary-assurance">يُعاد التحقق من الأسعار والشحن والمخزون على الخادم قبل إنشاء الطلب.</p>
        </aside>
        <div class="store-checkout-mobile-bar"><div><span>الإجمالي</span><x-storefront.price :amount="$totals['grand_total']" :currency="$totals['currency']" /></div><button type="submit" form="store-checkout-form" @disabled($shippingMethods->isEmpty() || $shippingFee === null || blank($paymentMethod) || $readinessBlockers !== []) wire:loading.attr="disabled" class="store-btn store-btn-primary">تأكيد الطلب</button></div>
    </form>
</div>
