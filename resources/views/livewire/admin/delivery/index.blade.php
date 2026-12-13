<div class="space-y-6" dir="rtl">
    @can('delivery.settle')<a class="kok-btn kok-btn-secondary" href="{{ route('admin.delivery.companies') }}">ذمم شركات التوصيل وتسوياتها</a>@endcan
    <x-page-header title="عمليات التوصيل" description="تجهيز الطلبات وفرزها ثم إرسالها ضمن دفعات موثقة."></x-page-header>
    @error('delivery') <p role="alert" class="text-red-600">{{ $message }}</p> @enderror
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        @foreach(['pending' => 'جديد', 'confirmed' => 'بانتظار التجهيز', 'processing' => 'قيد التجهيز', 'shipped' => 'مع المندوب', 'failed_delivery' => 'فشل التسليم'] as $key => $label)
            <div class="kok-card p-4"><strong class="block text-xl tabular-nums">{{ $counts[$key] ?? 0 }}</strong><span class="text-sm">{{ $label }}</span></div>
        @endforeach
    </div>
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <a class="kok-card p-4" href="#delivery-orders"><strong class="block text-xl tabular-nums">{{ $awaitingProcurement }}</strong><span class="text-sm">بانتظار توريد المورد</span></a>
        <a class="kok-card p-4" href="#delivery-orders"><strong class="block text-xl tabular-nums">{{ $preparedCount }}</strong><span class="text-sm">طلبات مجهزة</span></a>
        <a class="kok-card p-4" href="#delivery-orders"><strong class="block text-xl tabular-nums">{{ $draftBatchCount }}</strong><span class="text-sm">دفعات تنتظر الإرسال</span></a>
        <a class="kok-card p-4" href="#delivery-orders"><strong class="block text-xl tabular-nums">{{ $pendingReviewCount }}</strong><span class="text-sm">نتائج تنتظر الاعتماد</span></a>
        <a class="kok-card p-4" href="#delivery-orders"><strong class="block text-xl tabular-nums">{{ $returnedParcelCount }}</strong><span class="text-sm">طرود أُعيدت للمتجر</span></a>
        <a class="kok-card p-4" href="#delivery-orders"><strong class="block text-xl tabular-nums">{{ $overdueCount }}</strong><span class="text-sm">تكليفات تجاوزت يوماً</span></a>
        @can('delivery.settle') @if($custody->isNotEmpty())<a href="{{ route('admin.delivery.index', ['legacy' => 1]) }}#courier-collections" class="kok-card col-span-2 p-4"><strong class="block">عهد تاريخية تحتاج تسوية</strong>@foreach($custody as $currency => $amount)<span class="me-3 inline-block tabular-nums">{{ $amount }} {{ $currency }}</span>@endforeach</a>@endif @endcan
    </div>
    <section class="kok-card p-5" aria-label="التنبيهات التشغيلية">
        <h2 class="mb-3 text-lg font-bold">تنبيهات تتطلب إجراء</h2>
        @forelse($warnings as $warning)
            <p class="mb-2 flex items-center justify-between gap-3 border-b pb-2 text-sm last:mb-0 last:border-0 last:pb-0">
                <span>{{ $warning['label'] }}</span><strong class="tabular-nums">{{ $warning['count'] }}</strong>
            </p>
        @empty
            <p class="text-sm">لا توجد تنبيهات تشغيلية مفتوحة حالياً.</p>
        @endforelse
        @if($warnings !== [])
            <div class="mt-3 flex flex-wrap gap-2">
                @foreach($attentionBatches as $batch)
                    <a class="kok-btn kok-btn-secondary text-sm" href="{{ route('admin.delivery.batches.show', $batch) }}">{{ $batch->batch_number }} · {{ $batch->courier->name }}</a>
                @endforeach
            </div>
        @endif
    </section>
    @can('delivery.settle')
        @if($custody->isNotEmpty())<details id="courier-collections" class="kok-card space-y-4 p-5" @if(request()->boolean('legacy')) open @endif><summary class="cursor-pointer font-bold">تسوية أرصدة عهدة تاريخية</summary>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div><h2 class="text-lg font-bold">تحصيلات المندوبين</h2><p class="text-sm text-[var(--kok-muted)]">قبض العميل منفصل عن استلام المتجر؛ لا تُعدّ عهدة المندوب نقداً متاحاً في خزينة المتجر.</p></div>
                <a class="kok-btn kok-btn-secondary" href="#delivery-batches">جميع دفعات التوصيل</a>
            </div>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @forelse($courierCollections as $courier)
                    <article class="rounded-xl border border-[var(--kok-border)] p-4">
                        <h3 class="font-bold">{{ $courier->name }}</h3>
                        @foreach($courier->treasuryAccounts as $account)
                            <p class="mt-1 tabular-nums" dir="ltr">{{ rtrim(rtrim(number_format((float) $account->balance, 4, '.', ''), '0'), '.') }} {{ $account->currency_code }}</p>
                        @endforeach
                    </article>
                @empty
                    <p class="text-sm text-[var(--kok-muted)]">لا توجد عهدة غير مسوّاة حالياً.</p>
                @endforelse
            </div>
            <div class="overflow-x-auto"><table class="w-full min-w-[640px] text-sm"><thead><tr class="border-b text-right"><th class="p-3">الدفعة</th><th class="p-3">المندوب</th><th class="p-3">الطلبات</th><th class="p-3">التسويات</th><th class="p-3">المراجعة</th><th class="p-3">الإجراء</th></tr></thead><tbody>
                @forelse($collectionBatches as $batch)
                    <tr class="border-b"><td class="p-3">{{ $batch->batch_number }}</td><td class="p-3">{{ $batch->courier?->name }}</td><td class="p-3">{{ $batch->delivered_count }} مسلّم · {{ $batch->pending_count }} قيد التوصيل</td><td class="p-3">{{ $batch->settlements->count() }} تسوية</td><td class="p-3">{{ $batch->financialAdjustments->whereIn('status', ['pending', 'reviewed_unresolved'])->count() }} فرق مفتوح</td><td class="p-3"><a class="kok-btn kok-btn-secondary" href="{{ route('admin.delivery.batches.show', $batch) }}#batch-settlement">استلام المصاري من المندوب</a></td></tr>
                @empty
                    <tr><td class="p-4 text-center" colspan="6">لا توجد دفعات مرسلة بعد.</td></tr>
                @endforelse
            </tbody></table></div>
        </details>@endif
    @endcan
    <section id="delivery-orders" class="kok-card space-y-4 p-5">
        <h2 class="text-lg font-bold">تحديد الطلبات</h2>
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <label class="kok-field"><span class="kok-label">بحث</span><input class="kok-input" wire:model.live.debounce.400ms="search" placeholder="رقم الطلب أو اسم العميل"></label>
            <label class="kok-field"><span class="kok-label">الحالة</span><select class="kok-input" wire:model.live="status"><option value="">كل الحالات</option><option value="confirmed">مؤكد</option><option value="processing">قيد التجهيز</option><option value="shipped">خرج للتوصيل</option><option value="failed_delivery">فشل التسليم</option></select></label>
            <label class="kok-field"><span class="kok-label">المنطقة</span><select class="kok-input" wire:model.live="areaId"><option value="">كل المناطق</option>@foreach($areas as $area)<option value="{{ $area->id }}">{{ $area->name }}</option>@endforeach</select></label>
            <label class="kok-field"><span class="kok-label">طريقة التوصيل</span><select class="kok-input" wire:model.live="methodId"><option value="">كل الطرق</option>@foreach($methods as $method)<option value="{{ $method->id }}">{{ $method->name }}</option>@endforeach</select></label>
            <label class="kok-field"><span class="kok-label">الدفع</span><select class="kok-input" wire:model.live="paymentMethod"><option value="">جميع طرق الدفع</option>@foreach(\App\Enums\PaymentMethod::cases() as $method)<option value="{{ $method->value }}">{{ $method->label() }}</option>@endforeach</select></label>
            <label class="kok-field"><span class="kok-label">من تاريخ</span><input type="date" class="kok-input" wire:model.live="from"></label>
            <label class="kok-field"><span class="kok-label">إلى تاريخ</span><input type="date" class="kok-input" wire:model.live="to"></label>
        </div>
        <div class="overflow-x-auto"><table class="w-full min-w-[760px] text-sm"><thead><tr class="border-b text-right"><th class="p-3">اختيار</th><th class="p-3">الطلب</th><th class="p-3">العميل / المنطقة</th><th class="p-3">المرحلة</th><th class="p-3">الكمية</th><th class="p-3">المندوب</th><th class="p-3">التحصيل</th></tr></thead><tbody>@forelse($orders as $order)<tr class="border-b" wire:key="dispatch-order-{{ $order->id }}"><td class="p-3"><input type="checkbox" value="{{ $order->id }}" wire:model.live="selected" aria-label="تحديد {{ $order->order_number }}"></td><td class="p-3"><a class="underline" href="{{ route('admin.orders.show', $order) }}">{{ $order->order_number }}</a></td><td class="p-3">{{ $order->customer_name }}<br><small>{{ $order->shipping_area ?: '—' }}</small></td><td class="p-3">{{ $order->status->label() }}</td><td class="p-3 tabular-nums">{{ $order->items->sum('quantity') }}</td><td class="p-3">{{ $order->deliveryAssignment?->courier?->name ?: 'غير مكلف' }}</td><td class="p-3 tabular-nums">{{ $order->payment_method?->label() }} · {{ $order->grand_total }} {{ $order->currency }}</td></tr>@empty<tr><td colspan="7" class="p-6 text-center">لا توجد طلبات مطابقة.</td></tr>@endforelse</tbody></table></div>
        {{ $orders->links() }}
        <div class="flex flex-wrap items-end gap-3 border-t pt-4"><button type="button" class="kok-btn kok-btn-secondary" wire:click="prepareSelected" wire:loading.attr="disabled">تجهيز المحدد</button><label class="kok-field"><span class="kok-label">المندوب</span><select class="kok-input" wire:model="courierId"><option value="">اختر مندوباً</option>@foreach($couriers as $courier)<option value="{{ $courier->id }}">{{ $courier->name }}</option>@endforeach</select></label><button type="button" class="kok-btn kok-btn-primary" wire:click="createBatch" wire:loading.attr="disabled">إنشاء دفعة توصيل</button></div>
    </section>
    @if($picking->isNotEmpty())<section class="kok-card p-5"><h2 class="mb-3 text-lg font-bold">قائمة الالتقاط للمحدد</h2><div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">@foreach($picking as $row)<div class="flex justify-between gap-3 border p-3"><span>{{ $row->product_name }} <small dir="ltr">{{ $row->sku }}</small></span><strong class="tabular-nums">{{ $row->quantity }}</strong></div>@endforeach</div></section>@endif
    <section id="delivery-batches" class="kok-card p-5"><h2 class="mb-3 text-lg font-bold">دفعات التوصيل</h2><div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">@forelse($batches as $batch)<a class="border p-3 hover:underline" href="{{ route('admin.delivery.batches.show', $batch) }}"><strong>{{ $batch->batch_number }}</strong><span class="block text-sm">{{ $batch->courier->name }} · {{ $batch->assignments_count }} طلب · {{ $batch->status === 'draft' ? 'مسودة' : 'مرسلة' }}</span></a>@empty<p>لا توجد دفعات بعد.</p>@endforelse</div></section>
</div>
