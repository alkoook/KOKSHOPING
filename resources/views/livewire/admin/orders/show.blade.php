<div class="space-y-6">
    <x-page-header :title="'الطلب '.$order->order_number" description="تفاصيل الطلب والدفع والحركة التشغيلية في سجل واحد.">
        <a href="{{ route('admin.orders.index') }}" wire:navigate class="kok-btn kok-btn-secondary">العودة للطلبات</a>
    </x-page-header>

    @error('payment')<div class="rounded-xl border border-red-300 bg-red-50 p-4 text-sm font-bold text-red-700 dark:bg-red-950/20">{{ $message }}</div>@enderror
    @error('procurement')<div class="rounded-xl border border-red-300 bg-red-50 p-4 text-sm font-bold text-red-700 dark:bg-red-950/20">{{ $message }}</div>@enderror

    @if($order->status === \App\Enums\OrderStatus::FailedDelivery)
        <section class="kok-card space-y-3 p-5" aria-label="فحص الشحنة بعد فشل التسليم">
            <h2 class="font-black">استلام الشحنة بعد فشل التسليم</h2>
            <p class="text-sm kok-muted">يبقى المخزون محجوزاً حتى الاستلام الفعلي والفحص. يتاح تحريره هنا فقط إذا كان صالحاً للبيع؛ تُوقف حالات العزل والتلف إلى حين معالجة تقييمها محاسبياً.</p>
            @can('orders.update')
                <label class="kok-field"><span class="kok-label">محضر الاستلام والفحص *</span><textarea wire:model="inspectionNotes" rows="3" class="kok-input" placeholder="تاريخ الاستلام، نتيجة الفحص، واسم المستلم"></textarea></label>
                @error('inspectionNotes')<p class="text-sm text-red-600" role="alert">{{ $message }}</p>@enderror
                <button type="button" wire:click="confirmFailedShipmentReceipt" wire:confirm="هل استُلمت الشحنة فعلياً وفُحصت وثبت أنها صالحة للبيع؟" class="kok-btn kok-btn-primary">اعتماد الاستلام وتحرير الحجز</button>
            @endcan
        </section>
    @endif

    @if($order->payment_method === \App\Enums\PaymentMethod::ShamCash && $order->status === \App\Enums\OrderStatus::Cancelled && $order->payment_status === \App\Enums\PaymentStatus::Paid)
        <section class="kok-card space-y-3 p-5" aria-label="رد مقدم شام كاش">
            <h2 class="font-black">استرداد مقدم Sham Cash</h2>
            <p class="text-sm kok-muted">نفّذ التحويل الخارجي أولاً وتحقق من نجاحه. لا يُسجل الاسترداد محاسبياً قبل إدخال المرجع وتأكيد التنفيذ.</p>
            @if(auth()->user()->can('orders.update') && auth()->user()->can('accounting.payments.manage') && auth()->user()->can('accounting.treasury.manage'))
                <label class="kok-field"><span class="kok-label">مرجع التحويل الخارجي *</span><input wire:model="refundTransferReference" class="kok-input" autocomplete="off"></label>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="refundTransferConfirmed"><span>أؤكد تنفيذ التحويل الخارجي واستلام المستفيد له</span></label>
                @error('refundTransferReference')<p class="text-sm text-red-600" role="alert">{{ $message }}</p>@enderror
                @error('refundTransferConfirmed')<p class="text-sm text-red-600" role="alert">{{ $message }}</p>@enderror
                <button type="button" wire:click="confirmAdvanceRefund" wire:confirm="هل تم التحويل الخارجي فعلياً وتأكد وصوله؟" class="kok-btn kok-btn-danger">تسجيل استرداد المقدم</button>
            @endif
        </section>
    @endif

    @if($order->payment_method === \App\Enums\PaymentMethod::CashOnDelivery && $order->status === \App\Enums\OrderStatus::Delivered && $order->payment_status !== \App\Enums\PaymentStatus::Paid)
        <section class="kok-card space-y-3 p-5" aria-label="تحصيل الدفع عند التسليم">
            <h2 class="font-black">تحصيل الدفع عند التسليم</h2>
            <p class="text-sm kok-muted">اعتمد التحصيل فقط بعد قبض المندوب المبلغ فعلياً. سيبقى المبلغ في عهدته حتى تحويله إلى خزينة المتجر من صفحة الخزينة.</p>
            @if(auth()->user()->can('orders.update') && (auth()->user()->can('sales.create') || auth()->user()->can('accounting.payments.manage')))
                <div class="grid gap-3 md:grid-cols-2">
                    <label class="kok-field"><span class="kok-label">عهدة المندوب *</span><select wire:model="courierTreasuryAccountId" class="kok-input"><option value="">اختر العهدة</option>@foreach($courierAccounts as $account)<option value="{{ $account->id }}">{{ $account->name }} — {{ $account->currency_code }}</option>@endforeach</select></label>
                    <label class="kok-field"><span class="kok-label">مرجع إيصال التحصيل *</span><input wire:model="codReceiptReference" class="kok-input" autocomplete="off"></label>
                </div>
                @error('courierTreasuryAccountId')<p class="text-sm text-red-600" role="alert">{{ $message }}</p>@enderror
                @error('codReceiptReference')<p class="text-sm text-red-600" role="alert">{{ $message }}</p>@enderror
                <button type="button" wire:click="collectCod" wire:confirm="هل قبض المندوب المبلغ فعلياً وأصدر إيصال التحصيل؟" class="kok-btn kok-btn-primary">اعتماد التحصيل في عهدة المندوب</button>
            @endif
        </section>
    @endif

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1.35fr)_minmax(18rem,.65fr)]">
        <div class="space-y-6">
            <section class="kok-card p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div><p class="text-xs text-[var(--kok-muted)]">حالة الطلب</p><span class="kok-badge mt-1" data-status="{{ $order->status->value }}">{{ $order->status->label() }}</span></div>
                    <div class="text-end"><p class="text-xs text-[var(--kok-muted)]">حالة الدفع</p><span class="kok-badge mt-1" data-status="{{ $order->payment_status->value }}">{{ $order->payment_status->label() }}</span></div>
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
                            @if($item->variant?->product?->fulfillment_mode === \App\Enums\FulfillmentMode::SupplierSourced)
                                <tr><td colspan="4" class="bg-[var(--kok-surface-muted)]">
                                    @php($reservation = $item->supplierReservation)
                                    <div class="space-y-2 text-sm"><strong>توريد من المورد</strong>
                                        @if($reservation)<p class="text-xs text-[var(--kok-muted)]">الحجز: {{ $reservation->statusLabel() }} · كمية طلب العميل: {{ $item->quantity }} · المحجوز من المورد: {{ $reservation->quantity }} · المشترى فعلياً: {{ $reservation->consumed_quantity }} · المورد المعتمد: {{ $reservation->availability?->supplier?->name ?? '—' }} · حالة التوفر الحالية: {{ $reservation->availability?->effectiveStatusLabel() ?? '—' }}</p>@else<p class="text-xs text-red-600">لا يوجد سجل حجز لهذا البند.</p>@endif
                                        @forelse($item->supplierProcurements as $procurement)
                                            <div class="rounded-lg border p-3"><p>شراء فعلي: {{ $procurement->quantity }} × {{ $procurement->original_unit_cost }} {{ $procurement->original_currency }} · {{ $procurement->purchased_at->format('Y-m-d H:i') }}</p><p class="text-xs text-[var(--kok-muted)]">المورد: {{ $procurement->supplier?->name ?? '—' }} · سجله: {{ $procurement->recorder?->name }}</p>@if($procurement->supplier_receipt_reference)<p class="text-xs">مرجع المستند: {{ $procurement->supplier_receipt_reference }}</p>@endif @if($procurement->private_receipt_path)<a class="kok-btn kok-btn-secondary mt-2" href="{{ route('admin.supplier-procurements.receipt', $procurement) }}">تنزيل مستند المورد الخاص</a>@endif</div>
                                        @empty<p class="text-xs text-[var(--kok-muted)]">لم يسجل شراء فعلي بعد. التكلفة المقدرة لا تعد شراءً أو مصروفاً.</p>@endforelse
                                        @if($reservation?->status === 'reserved')
                                            @can('supplier_procurements.manage')
                                                <div class="supplier-procurement-form mt-3 grid min-w-0 grid-cols-1 gap-3 rounded-lg border p-3 sm:grid-cols-2 2xl:grid-cols-3">
                                                    <label class="kok-field"><span class="kok-label">الكمية المشتراة فعلياً *</span><input wire:model="procurementInputs.{{ $item->id }}.quantity" value="{{ $item->quantity }}" inputmode="decimal" class="kok-input"></label>
                                                    <label class="kok-field"><span class="kok-label">تكلفة الوحدة الفعلية *</span><input wire:model="procurementInputs.{{ $item->id }}.unit_cost" inputmode="decimal" class="kok-input"></label>
                                                    <label class="kok-field"><span class="kok-label">العملة الأصلية *</span><select wire:model="procurementInputs.{{ $item->id }}.currency" class="kok-input"><option value="">اختر</option>@foreach($currencies as $currency)<option value="{{ $currency->code }}">{{ $currency->code }}</option>@endforeach</select></label>
                                                    <label class="kok-field"><span class="kok-label">فئة الليرة السورية</span><select wire:model="procurementInputs.{{ $item->id }}.denomination" class="kok-input"><option value="new">الليرة الجديدة</option><option value="old">الليرة القديمة</option></select></label>
                                                    <label class="kok-field"><span class="kok-label">المورد الفعلي</span><select wire:model="procurementInputs.{{ $item->id }}.supplier_id" class="kok-input"><option value="">المورد المؤكد إن وجد</option>@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}">{{ $supplier->name }}</option>@endforeach</select></label>
                                                    <label class="kok-field"><span class="kok-label">وقت الشراء الفعلي *</span><input type="datetime-local" wire:model="procurementInputs.{{ $item->id }}.purchased_at" class="kok-input"></label>
                                                    <label class="kok-field"><span class="kok-label">مرجع فاتورة/إيصال المورد</span><input wire:model="procurementInputs.{{ $item->id }}.reference" class="kok-input"></label>
                                                    <label class="kok-field"><span class="kok-label">إرفاق مستند خاص (PDF/صورة)</span><input type="file" wire:model="procurementInputs.{{ $item->id }}.receipt" accept="application/pdf,image/jpeg,image/png,image/webp" class="kok-input"></label>
                                                    <label class="kok-field sm:col-span-2 2xl:col-span-3"><span class="kok-label">ملاحظات داخلية</span><textarea wire:model="procurementInputs.{{ $item->id }}.notes" rows="2" class="kok-input"></textarea></label>
                                                    <button type="button" wire:click="recordSupplierProcurement({{ $item->id }})" wire:loading.attr="disabled" class="kok-btn kok-btn-primary sm:col-span-2 2xl:col-span-3">تسجيل الشراء الفعلي</button>
                                                </div>
                                                @foreach(['quantity', 'unit_cost', 'currency', 'purchased_at', 'receipt'] as $field)@error('procurementInputs.'.$item->id.'.'.$field)<p class="text-xs text-red-600">{{ $message }}</p>@enderror @endforeach
                                            @endcan
                                        @endif
                                    </div>
                                </td></tr>
                            @endif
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
