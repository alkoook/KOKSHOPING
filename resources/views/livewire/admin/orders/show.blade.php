<div class="space-y-6">
    <x-page-header :title="'الطلب '.$order->order_number" description="تفاصيل الطلب والدفع والحركة التشغيلية في سجل واحد.">
        <a href="{{ route('admin.orders.index') }}" wire:navigate class="kok-btn kok-btn-secondary">العودة للطلبات</a>
    </x-page-header>

    @error('payment')<div class="rounded-xl border border-red-300 bg-red-50 p-4 text-sm font-bold text-red-700 dark:bg-red-950/20">{{ $message }}</div>@enderror

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1.35fr)_minmax(18rem,.65fr)]">
        <div class="space-y-6">
            <section class="kok-card p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div><p class="text-xs text-[var(--kok-muted)]">حالة الطلب</p><span class="kok-badge mt-1">{{ $order->status->label() }}</span></div>
                    <div class="text-end"><p class="text-xs text-[var(--kok-muted)]">حالة الدفع</p><span class="kok-badge mt-1">{{ $order->payment_status->label() }}</span></div>
                </div>
                <dl class="mt-5 grid gap-4 text-sm sm:grid-cols-2">
                    <div><dt class="kok-muted">تاريخ الإنشاء</dt><dd class="mt-1 font-bold">{{ $order->created_at->format('Y-m-d H:i') }}</dd></div>
                    <div><dt class="kok-muted">المستودع</dt><dd class="mt-1 font-bold">{{ $order->warehouse?->name ?? '—' }}</dd></div>
                    <div><dt class="kok-muted">طريقة الدفع</dt><dd class="mt-1 font-bold">{{ $order->payment_method?->label() ?? '—' }}</dd></div>
                    <div><dt class="kok-muted">رقم التتبع</dt><dd class="mt-1 break-all font-mono text-xs">{{ $order->tracking_token ?? '—' }}</dd></div>
                </dl>
            </section>

            <section class="kok-table-wrap">
                <table class="kok-table">
                    <thead><tr><th>المنتج</th><th>الكمية</th><th>سعر الوحدة</th><th>الإجمالي</th></tr></thead>
                    <tbody>
                        @foreach($order->items as $item)
                            <tr>
                                <td><p class="font-extrabold">{{ $item->product_name }}</p><p class="text-xs text-[var(--kok-muted)]" dir="ltr">{{ $item->sku }}</p>@if($item->attributes_snapshot)<p class="mt-1 text-xs text-[var(--kok-muted)]">{{ collect($item->attributes_snapshot)->pluck('value')->join('، ') }}</p>@endif</td>
                                <td>{{ number_format((float) $item->quantity, 3) }}</td>
                                <td dir="ltr">{{ number_format((float) $item->unit_price, 2) }} {{ $order->currency }}</td>
                                <td dir="ltr">{{ number_format((float) $item->line_total, 2) }} {{ $order->currency }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>

            <section class="kok-card p-5">
                <h2 class="font-black">محاولات الدفع</h2>
                <div class="mt-4 space-y-4">
                    @forelse($order->paymentAttempts as $attempt)
                        <div class="rounded-xl border p-4">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div><p class="font-extrabold">{{ $attempt->method->label() }}</p><p class="mt-1 text-xs text-[var(--kok-muted)]">المرجع: <span dir="ltr">{{ $attempt->reference }}</span></p></div>
                                <span class="kok-badge">{{ $attempt->status->label() }}</span>
                            </div>
                            <p class="mt-3 font-black" dir="ltr">{{ number_format((float) $attempt->amount, 2) }} {{ $attempt->currency }}</p>
                            @if($attempt->verified_at)<p class="mt-2 text-xs text-[var(--kok-muted)]">راجعه {{ $attempt->verifier?->name }} في {{ $attempt->verified_at->format('Y-m-d H:i') }}</p>@endif
                            @if($attempt->rejection_reason)<p class="mt-2 text-sm text-red-600">سبب الرفض: {{ $attempt->rejection_reason }}</p>@endif
                            @if($attempt->status === \App\Enums\PaymentAttemptStatus::PendingVerification)
                                @can('orders.update')
                                    <div class="mt-4 grid gap-2 sm:grid-cols-[auto_minmax(10rem,1fr)_auto]">
                                        <button type="button" wire:click="verifyPayment({{ $attempt->id }})" wire:confirm="هل تحققت من وصول الدفعة فعلياً؟" class="kok-btn kok-btn-primary">تأكيد الدفعة</button>
                                        <input wire:model="rejectionReason" class="kok-input" placeholder="سبب الرفض">
                                        <button type="button" wire:click="rejectPayment({{ $attempt->id }})" class="kok-btn kok-btn-danger">رفض المرجع</button>
                                    </div>
                                @endcan
                            @endif
                        </div>
                    @empty
                        <p class="text-sm text-[var(--kok-muted)]">لا توجد محاولات دفع لهذا الطلب.</p>
                    @endforelse
                </div>
            </section>
        </div>

        <aside class="space-y-6">
            <section class="kok-card p-5">
                <h2 class="font-black">العميل والتوصيل</h2>
                <dl class="mt-4 space-y-3 text-sm">
                    <div><dt class="kok-muted">الاسم</dt><dd class="font-bold">{{ $order->customer_name }}</dd></div>
                    <div><dt class="kok-muted">الهاتف</dt><dd class="font-bold" dir="ltr">{{ $order->customer_phone }}</dd></div>
                    @if($order->customer_alternative_phone)<div><dt class="kok-muted">هاتف بديل</dt><dd class="font-bold" dir="ltr">{{ $order->customer_alternative_phone }}</dd></div>@endif
                    <div><dt class="kok-muted">العنوان</dt><dd class="font-bold">{{ collect([$order->shipping_region, $order->shipping_city, $order->shipping_area, $order->shipping_address])->filter()->implode('، ') }}</dd></div>
                    @if($order->shipping_landmark)<div><dt class="kok-muted">علامة مميزة</dt><dd>{{ $order->shipping_landmark }}</dd></div>@endif
                    @if($order->notes)<div><dt class="kok-muted">ملاحظات</dt><dd class="whitespace-pre-line">{{ $order->notes }}</dd></div>@endif
                </dl>
            </section>

            <section class="kok-card p-5">
                <h2 class="font-black">ملخص المبلغ</h2>
                <dl class="mt-4 space-y-3 text-sm">
                    <div class="flex justify-between"><dt class="kok-muted">المجموع</dt><dd dir="ltr">{{ number_format((float) $order->subtotal, 2) }} {{ $order->currency }}</dd></div>
                    <div class="flex justify-between"><dt class="kok-muted">الخصم</dt><dd dir="ltr">{{ number_format((float) $order->discount_total, 2) }} {{ $order->currency }}</dd></div>
                    <div class="flex justify-between"><dt class="kok-muted">التوصيل</dt><dd dir="ltr">{{ number_format((float) $order->shipping_total, 2) }} {{ $order->currency }}</dd></div>
                    <div class="flex justify-between border-t pt-3 text-lg font-black"><dt>الإجمالي</dt><dd dir="ltr">{{ number_format((float) $order->grand_total, 2) }} {{ $order->currency }}</dd></div>
                </dl>
            </section>

            <section class="kok-card p-5">
                <h2 class="font-black">سجل الحالات</h2>
                <ol class="mt-4 space-y-4">
                    @foreach($order->statusHistory->sortByDesc('created_at') as $history)
                        <li class="border-s-2 border-[var(--kok-accent)] ps-3 text-sm"><p class="font-bold">{{ $history->to_status->label() }}</p><p class="text-xs text-[var(--kok-muted)]">{{ $history->created_at->format('Y-m-d H:i') }} · {{ $history->actor?->name ?? 'النظام' }}</p></li>
                    @endforeach
                </ol>
            </section>
        </aside>
    </div>
</div>
