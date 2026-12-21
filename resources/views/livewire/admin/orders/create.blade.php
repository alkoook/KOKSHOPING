<div class="space-y-5" dir="rtl" x-data x-on:manual-order-focus-search.window="$refs.productSearch?.focus()">
    <x-page-header title="إنشاء طلب يدوي" description="أدخل طلب التواصل الاجتماعي واحجز المنتجات دون تسجيل قبض أو فاتورة قبل التسليم." />
    <form wire:submit="submit" class="grid gap-5 xl:grid-cols-[minmax(0,1.4fr)_minmax(19rem,0.6fr)]">
        <div class="space-y-5">
            <section class="kok-card space-y-4 p-4 sm:p-6">
                <h2 class="text-lg font-bold">العميل والتوصيل</h2>
                <label class="kok-field"><span class="kok-label">البحث عن عميل مسجل</span><input wire:model.live.debounce.300ms="customerSearch" class="kok-input" placeholder="الاسم أو رقم الهاتف"></label>
                @if($customers->isNotEmpty())<div class="max-h-48 overflow-y-auto rounded-xl border border-[var(--kok-border)]">@foreach($customers as $customer)<button type="button" wire:key="customer-{{ $customer->id }}" wire:click="selectCustomer({{ $customer->id }})" class="flex w-full items-center justify-between gap-3 border-b border-[var(--kok-border)] px-4 py-3 text-start hover:bg-[var(--kok-surface-raised)]"><span>{{ $customer->name }}</span><span dir="ltr">{{ $customer->phone }}</span></button>@endforeach</div>@endif
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="kok-field"><span class="kok-label">الاسم الثلاثي *</span><input wire:model="name" class="kok-input" autocomplete="name">@error('name')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                    <label class="kok-field"><span class="kok-label">رقم الموبايل *</span><input wire:model="phone" class="kok-input" inputmode="tel" dir="ltr">@error('phone')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                    <label class="kok-field"><span class="kok-label">هاتف إضافي</span><input wire:model="alternativePhone" class="kok-input" inputmode="tel" dir="ltr"></label>
                    <label class="kok-field"><span class="kok-label">مصدر الطلب *</span><select wire:model="source" class="kok-input"><option value="instagram">إنستغرام</option><option value="facebook">فيسبوك</option><option value="whatsapp">واتساب</option><option value="phone">اتصال هاتفي</option><option value="direct">طلب مباشر</option><option value="other">أخرى</option></select></label>
                    <label class="kok-field"><span class="kok-label">عملة الطلب *</span><select wire:model.live="currency" class="kok-input">@foreach($currencies as $availableCurrency)<option value="{{ $availableCurrency->code }}">{{ $availableCurrency->code }}</option>@endforeach</select></label>
                </div>
                <label class="kok-field"><span class="kok-label">العنوان التفصيلي *</span><textarea wire:model="address" rows="2" class="kok-input"></textarea>@error('address')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="kok-field"><span class="kok-label">طريقة التوصيل *</span><select wire:model.live="shippingMethodId" class="kok-input"><option value="">اختر طريقة التوصيل</option>@foreach($shippingMethods as $method)<option value="{{ $method->id }}">{{ $method->name }}</option>@endforeach</select></label>
                    <label class="kok-field"><span class="kok-label">منطقة التوصيل *</span><select wire:model.live="shippingAreaId" class="kok-input"><option value="">اختر المنطقة</option>@foreach($shippingMethods->firstWhere('id', $shippingMethodId)?->areas ?? [] as $area)<option value="{{ $area->id }}">{{ $area->name }}</option>@endforeach</select></label>
                </div>
                <label class="kok-field"><span class="kok-label">تعليمات للعميل والتوصيل</span><textarea wire:model="notes" rows="2" class="kok-input"></textarea></label>
                <label class="kok-field"><span class="kok-label">ملاحظة إدارية داخلية</span><textarea wire:model="internalNotes" rows="2" class="kok-input"></textarea></label>
            </section>
            <section class="kok-card space-y-4 p-4 sm:p-6">
                <h2 class="text-lg font-bold">المنتجات</h2>
                <label class="kok-field"><span class="kok-label">البحث بالاسم أو SKU أو الباركود</span><input x-ref="productSearch" wire:model.live.debounce.250ms="productSearch" class="kok-input" autocomplete="off" placeholder="اكتب اسم المنتج أو امسح الباركود"></label>
                @error('productSearch')<p role="alert" class="text-rose-600">{{ $message }}</p>@enderror
                @if($products->isNotEmpty())<div class="max-h-72 overflow-y-auto rounded-xl border border-[var(--kok-border)]">@foreach($products as $product)<button type="button" wire:key="product-{{ $product->id }}" wire:click="addProduct({{ $product->id }})" class="flex w-full flex-wrap items-center justify-between gap-2 border-b border-[var(--kok-border)] px-4 py-3 text-start hover:bg-[var(--kok-surface-raised)]"><span>{{ $product->product->name }} — {{ $product->name ?: $product->sku }}</span><span class="text-sm">{{ $product->effectivePrice($currency) }} {{ $currency }} · المتاح {{ $product->availableQuantity() }}</span></button>@endforeach</div>@endif
                @foreach($cart as $id => $quantity)@if($selectedVariants->has($id))<div wire:key="selected-{{ $id }}" class="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--kok-border)] py-3"><div><strong>{{ $selectedVariants[$id]->product->name }} — {{ $selectedVariants[$id]->name ?: $selectedVariants[$id]->sku }}</strong><p class="text-sm kok-muted">{{ $quotes[$id]['line_total'] ?? '0' }} {{ $currency }}</p></div><div class="flex items-center gap-2"><button type="button" wire:click="changeQuantity({{ $id }}, {{ $quantity - 1 }})" class="kok-btn kok-btn-secondary" aria-label="إنقاص الكمية">−</button><span>{{ $quantity }}</span><button type="button" wire:click="changeQuantity({{ $id }}, {{ $quantity + 1 }})" class="kok-btn kok-btn-secondary" aria-label="زيادة الكمية">+</button></div></div>@endif @endforeach
                <label class="kok-field"><span class="kok-label">الباقات الجاهزة</span><input wire:model.live.debounce.250ms="bundleSearch" class="kok-input" placeholder="ابحث عن باقة"></label>
                @if($bundles->isNotEmpty())<div class="max-h-48 overflow-y-auto rounded-xl border border-[var(--kok-border)]">@foreach($bundles as $bundle)<button type="button" wire:key="bundle-{{ $bundle->id }}" wire:click="addBundle({{ $bundle->id }})" class="flex w-full items-center justify-between gap-3 border-b border-[var(--kok-border)] px-4 py-3 text-start hover:bg-[var(--kok-surface-raised)]"><span>{{ $bundle->name }}</span><span dir="ltr">{{ $bundle->price($currency) }} {{ $currency }}</span></button>@endforeach</div>@endif
                @foreach($bundleCart as $id => $quantity)@if($selectedBundles->has($id))<div wire:key="selected-bundle-{{ $id }}" class="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--kok-border)] py-3"><div><strong>{{ $selectedBundles[$id]->name }}</strong><p class="text-sm kok-muted">{{ $bundleQuotes[$id]['line_total'] ?? '0' }} {{ $currency }}</p></div><div class="flex items-center gap-2"><button type="button" wire:click="changeBundleQuantity({{ $id }}, {{ $quantity - 1 }})" class="kok-btn kok-btn-secondary" aria-label="إنقاص كمية الباقة">−</button><span>{{ $quantity }}</span><button type="button" wire:click="changeBundleQuantity({{ $id }}, {{ $quantity + 1 }})" class="kok-btn kok-btn-secondary" aria-label="زيادة كمية الباقة">+</button></div></div>@endif @endforeach
                @error('cart')<p role="alert" class="text-rose-600">{{ $message }}</p>@enderror
                @error('bundleSearch')<p role="alert" class="text-rose-600">{{ $message }}</p>@enderror
            </section>
            @can('sales.create')
                <section class="kok-card space-y-3 p-4 sm:p-6">
                    <h2 class="text-lg font-bold">تعديل تجاري مصرح به</h2>
                    <p class="text-sm kok-muted">الخصم اليدوي يحل محل العرض التلقائي بالكامل، ولا يتراكم معه. لا يمكن تطبيقه على باقة ذات سعر مستقل.</p>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="kok-field"><span class="kok-label">طريقة الخصم</span><select wire:model.live="manualDiscountType" class="kok-input"><option value="">العروض التلقائية فقط</option><option value="fixed">مبلغ خصم ثابت</option><option value="percentage">نسبة مئوية</option><option value="final_total">إجمالي منتجات متفق عليه</option></select></label>
                        @if($manualDiscountType !== '')<label class="kok-field"><span class="kok-label">القيمة</span><input wire:model.live.debounce.300ms="manualDiscountValue" class="kok-input" inputmode="decimal" dir="ltr"></label>@endif
                    </div>
                    @if($manualDiscountType !== '')<label class="kok-field"><span class="kok-label">سبب الخصم *</span><input wire:model="manualDiscountReason" class="kok-input" maxlength="500"></label>@endif
                    <div class="grid gap-3 sm:grid-cols-2"><label class="kok-field"><span class="kok-label">أجرة توصيل مخصصة</span><input wire:model.live.debounce.300ms="shippingOverrideAmount" class="kok-input" inputmode="decimal" dir="ltr" placeholder="اتركه فارغاً لاستخدام أجرة المنطقة"></label>@if($shippingOverrideAmount !== '')<label class="kok-field"><span class="kok-label">سبب تعديل أجرة التوصيل *</span><input wire:model="shippingOverrideReason" class="kok-input" maxlength="500"></label>@endif</div>
                    @error('manualDiscountValue')<p role="alert" class="text-rose-600">{{ $message }}</p>@enderror
                    @error('manualDiscountType')<p role="alert" class="text-rose-600">{{ $message }}</p>@enderror
                    @error('manualDiscountReason')<p role="alert" class="text-rose-600">{{ $message }}</p>@enderror
                    @error('shippingOverrideAmount')<p role="alert" class="text-rose-600">{{ $message }}</p>@enderror
                    @error('shippingOverrideReason')<p role="alert" class="text-rose-600">{{ $message }}</p>@enderror
                </section>
            @endcan
        </div>
        <aside class="kok-card h-fit space-y-4 p-4 sm:p-6 xl:sticky xl:top-6">
            <h2 class="text-lg font-bold">ملخص الطلب</h2>
            <div class="flex justify-between gap-3"><span>قيمة المنتجات</span><strong dir="ltr">{{ $subtotal }} {{ $currency }}</strong></div>
            <div class="flex justify-between gap-3"><span>{{ $manualDiscountType ? 'الخصم اليدوي بدلاً من العرض' : 'العروض' }}</span><strong dir="ltr">−{{ $discount }} {{ $currency }}</strong></div>
            <div class="flex justify-between gap-3"><span>التوصيل</span><strong dir="ltr">{{ $shippingFee }} {{ $currency }}</strong></div>
            <div class="flex justify-between gap-3 border-t border-[var(--kok-border)] pt-3 text-lg"><span>الإجمالي</span><strong dir="ltr">{{ $total }} {{ $currency }}</strong></div>
            <label class="kok-field"><span class="kok-label">طريقة الدفع</span><select wire:model.live="paymentMethod" class="kok-input"><option value="cash_on_delivery">الدفع عند الاستلام — غير مدفوع</option><option value="sham_cash">شام كاش — بانتظار التحقق</option></select></label>
            @if($paymentMethod === 'sham_cash')<label class="kok-field"><span class="kok-label">مرجع التحويل *</span><input wire:model="paymentReference" class="kok-input"></label>@endif
            <p class="text-sm kok-muted">لا يسجل إنشاء الطلب قبضاً أو إيراداً؛ يُعتمد الدفع والتسليم في مساراتهما الحالية.</p>
            @error('submit')<p role="alert" class="text-rose-600">{{ $message }}</p>@enderror
            <button type="submit" wire:loading.attr="disabled" wire:target="submit" class="kok-btn kok-btn-primary w-full">حفظ الطلب وحجز المنتجات</button>
            <a href="{{ route('admin.orders.index') }}" wire:navigate class="kok-btn kok-btn-secondary w-full text-center">العودة إلى الطلبات</a>
        </aside>
    </form>
</div>
