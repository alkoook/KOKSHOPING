<div class="space-y-6">
    <x-page-header :title="'الطلب '.$order->order_number" description="تفاصيل الطلب والدفع والحركة التشغيلية في سجل واحد.">
        @if(in_array($order->status, [\App\Enums\OrderStatus::Confirmed, \App\Enums\OrderStatus::Processing, \App\Enums\OrderStatus::Shipped, \App\Enums\OrderStatus::Delivered, \App\Enums\OrderStatus::FailedDelivery], true))
            @can('orders.view')<a href="{{ route('admin.orders.labels', ['selected_ids' => [$order->id]]) }}" target="_blank" rel="noopener" class="kok-btn kok-btn-primary">طباعة الطلب</a>@endcan
        @endif
        <a href="{{ route('admin.orders.index') }}" wire:navigate class="kok-btn kok-btn-secondary">العودة للطلبات</a>
    </x-page-header>

    @php
        $stages = [\App\Enums\OrderStatus::Pending, \App\Enums\OrderStatus::Confirmed, \App\Enums\OrderStatus::Processing, \App\Enums\OrderStatus::Shipped, \App\Enums\OrderStatus::Delivered];
        $currentStage = array_search($order->status, $stages, true);
        $supplierItems = $order->items->filter(fn ($item) => $item->variant?->product?->fulfillment_mode === \App\Enums\FulfillmentMode::SupplierSourced);
        $pendingProcurement = $supplierItems->filter(fn ($item) => $item->supplierReservation?->status === 'reserved');
        $nextTransitions = $order->status->allowedTransitions();
    @endphp
    <section class="kok-card space-y-5 p-5" aria-label="مسار الطلب">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div><h2 class="text-lg font-black">مرحلة الطلب: {{ $order->status->label() }}</h2><p class="kok-muted mt-1 text-sm">اختر الإجراء التالي بعد إتمام المتطلبات الفعلية. الدفع والتسوية مستقلان عن مرحلة التوصيل.</p></div>
            @if($nextTransitions)
                <div class="flex flex-wrap gap-2">@can('orders.update')@foreach($nextTransitions as $next)@if($next !== \App\Enums\OrderStatus::Delivered || auth()->user()->can('sales.create'))<button type="button" class="kok-btn {{ $next === \App\Enums\OrderStatus::Cancelled || $next === \App\Enums\OrderStatus::FailedDelivery ? 'kok-btn-danger' : 'kok-btn-primary' }}" wire:click="changeStatus('{{ $next->value }}')" data-kok-confirm="تأكيد نقل الطلب إلى {{ $next->label() }}؟" wire:loading.attr="disabled">{{ $next->label() }}</button>@endif @endforeach@endcan</div>
            @endif
        </div>
        <ol class="grid gap-2 text-sm sm:grid-cols-5" aria-label="الجدول الزمني للطلب">
            @foreach($stages as $index => $stage)
                <li class="rounded-lg border p-3 {{ $order->status === $stage ? 'border-[var(--kok-accent)] bg-[var(--kok-surface-muted)] font-bold' : 'border-[var(--kok-border)]' }}" @if($order->status === $stage) aria-current="step" @endif><span class="block text-xs kok-muted">{{ $index + 1 }} / 5</span>{{ $stage->label() }}@if($currentStage !== false && $index < $currentStage)<span class="block text-xs">مكتملة</span>@endif</li>
            @endforeach
        </ol>
        @if($currentStage === false)<p class="text-sm font-bold text-amber-700 dark:text-amber-300">توقفت الدورة المعتادة عند: {{ $order->status->label() }}. راجع سجل الحالات أدناه.</p>@endif
        <dl class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
            <div><dt class="kok-muted">التوريد</dt><dd class="font-bold">{{ $supplierItems->isEmpty() ? 'لا يتطلب توريداً خارجياً' : ($pendingProcurement->isEmpty() ? 'مكتمل أو بانتظار التحقق النهائي' : 'يتطلب شراء فعلي: '.$pendingProcurement->count().' بند') }}</dd></div>
            <div><dt class="kok-muted">الدفع</dt><dd><span class="kok-badge" data-status="{{ $order->payment_status->value }}">{{ $order->payment_status->label() }}</span></dd></div>
            <div><dt class="kok-muted">التسليم</dt><dd class="font-bold">{{ $order->status === \App\Enums\OrderStatus::Delivered ? 'تم تأكيد التسليم' : ($order->status === \App\Enums\OrderStatus::FailedDelivery ? 'فشل التسليم — يلزم استلام وفحص' : 'لم يؤكد التسليم بعد') }}</dd></div>
            <div><dt class="kok-muted">التسوية المالية</dt><dd class="font-bold">{{ $order->salesInvoice ? ($order->salesInvoice->payments->contains(fn ($payment) => $payment->settlementPayment?->treasuryAccount?->type === \App\Enums\TreasuryAccountType::Courier) ? 'قبض تاريخي بعهدة المندوب — راجع سجل التسوية' : ($order->payment_status === \App\Enums\PaymentStatus::Paid ? 'فاتورة ودفع مسجلان في خزينة المتجر' : 'فاتورة وذمة قائمة — لم يُقبض كامل المبلغ')) : ($order->payment_method === \App\Enums\PaymentMethod::ShamCash && $order->payment_status === \App\Enums\PaymentStatus::Paid ? 'مقدم عميل مسجل — ينتظر الفاتورة' : 'لا توجد فاتورة معتمدة بعد') }}</dd></div>
        </dl>
        @if($order->salesInvoice && auth()->user()->can('sales.view'))
            <a href="{{ route('admin.sales.show', $order->salesInvoice) }}" wire:navigate class="kok-btn kok-btn-secondary w-fit">عرض فاتورة البيع {{ $order->salesInvoice->invoice_number }}</a>
        @endif
    </section>
    @error('orderStatus')<p class="text-sm text-red-600" role="alert">{{ $message }}</p>@enderror

    @if(auth()->user()->can('orders.update') && auth()->user()->can('sales.create') && in_array($order->status, [\App\Enums\OrderStatus::Pending, \App\Enums\OrderStatus::Confirmed, \App\Enums\OrderStatus::Processing], true) && $order->payment_status === \App\Enums\PaymentStatus::Unpaid && ! $order->salesInvoice && $order->paymentAttempts->isEmpty() && $order->payments->isEmpty() && $order->items->every(fn ($item) => $item->bundle_id === null))
        <section class="kok-card space-y-3 p-5" aria-label="تعديل خصم الطلب">
            <h2 class="font-black">تعديل خصم الطلب</h2>
            <p class="kok-muted text-sm">الخصم اليدوي إضافة إلى العروض التلقائية، ويستبدل أي خصم يدوي سابق. يطبّق على المنتجات فقط قبل الشحن والفوترة أو تسجيل الدفعات.</p>
            <form wire:submit="adjustDiscount" class="grid gap-3 md:grid-cols-3">
                <label class="kok-field"><span class="kok-label">طريقة الخصم</span><select wire:model="discountType" class="kok-input"><option value="">اختر الطريقة</option><option value="fixed">مبلغ ثابت</option><option value="percentage">نسبة مئوية</option><option value="final_total">الإجمالي النهائي للمنتجات بعد العروض</option></select></label>
                <label class="kok-field"><span class="kok-label">القيمة {{ $order->currency }}</span><input wire:model="discountValue" inputmode="decimal" class="kok-input"></label>
                <label class="kok-field md:col-span-3"><span class="kok-label">سبب التعديل *</span><input wire:model="discountReason" class="kok-input" maxlength="500"></label>
                @error('discountType')<p class="text-sm text-red-600 md:col-span-3" role="alert">{{ $message }}</p>@enderror
                @error('discountValue')<p class="text-sm text-red-600 md:col-span-3" role="alert">{{ $message }}</p>@enderror
                @error('discountReason')<p class="text-sm text-red-600 md:col-span-3" role="alert">{{ $message }}</p>@enderror
                <button type="submit" class="kok-btn kok-btn-primary md:col-span-3" wire:loading.attr="disabled" data-kok-confirm="تأكيد تعديل خصم الطلب وتسجيل السبب في سجل التدقيق؟">حفظ الخصم المعدّل</button>
            </form>
        </section>
    @endif

    @error('payment')<div class="rounded-xl border border-red-300 bg-red-50 p-4 text-sm font-bold text-red-700 dark:bg-red-950/20">{{ $message }}</div>@enderror
    @error('procurement')<div class="rounded-xl border border-red-300 bg-red-50 p-4 text-sm font-bold text-red-700 dark:bg-red-950/20">{{ $message }}</div>@enderror

    @if($order->status === \App\Enums\OrderStatus::FailedDelivery)
        <section class="kok-card space-y-3 p-5" aria-label="فحص الشحنة بعد فشل التسليم">
            <h2 class="font-black">استلام الشحنة بعد فشل التسليم</h2>
            <p class="text-sm kok-muted">يبقى المخزون محجوزاً حتى الاستلام الفعلي والفحص. يتاح تحريره هنا فقط إذا كان صالحاً للبيع؛ تُوقف حالات العزل والتلف إلى حين معالجة تقييمها محاسبياً.</p>
            @can('orders.update')
                <label class="kok-field"><span class="kok-label">محضر الاستلام والفحص *</span><textarea wire:model="inspectionNotes" rows="3" class="kok-input" placeholder="تاريخ الاستلام، نتيجة الفحص، واسم المستلم"></textarea></label>
                @error('inspectionNotes')<p class="text-sm text-red-600" role="alert">{{ $message }}</p>@enderror
                <button type="button" wire:click="confirmFailedShipmentReceipt" data-kok-confirm="هل استُلمت الشحنة فعلياً وفُحصت وثبت أنها صالحة للبيع؟" class="kok-btn kok-btn-primary">اعتماد الاستلام وتحرير الحجز</button>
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
                <button type="button" wire:click="confirmAdvanceRefund" data-kok-confirm="هل تم التحويل الخارجي فعلياً وتأكد وصوله؟" class="kok-btn kok-btn-danger">تسجيل استرداد المقدم</button>
            @endif
        </section>
    @endif

    @if($order->payment_method === \App\Enums\PaymentMethod::CashOnDelivery && ($order->status === \App\Enums\OrderStatus::Delivered || ($order->status === \App\Enums\OrderStatus::Shipped && ! $order->deliveryAssignment?->active_order_id)) && $order->payment_status !== \App\Enums\PaymentStatus::Paid)
        <section class="kok-card space-y-3 p-5" aria-label="تحصيل الدفع عند التسليم">
            <h2 class="font-black">تأكيد قبض المتجر</h2>
            <p class="text-sm kok-muted">التسليم وحده لا يثبت قبضاً. سجّل المبلغ الذي وصل فعلياً إلى صندوق المتجر؛ ويمكن تأكيد التسليم والقبض معاً للطلب المشحون دون تكليف مندوب نشط.</p>
            @if(auth()->user()->can('orders.update') && (auth()->user()->can('sales.create') || auth()->user()->can('accounting.payments.manage')))
                <label class="kok-field"><span class="kok-label">صندوق الاستلام</span><select wire:model="codTreasuryAccountId" class="kok-input"><option value="">اختر الصندوق</option>@foreach($storeCashboxes as $cashbox)<option value="{{ $cashbox->id }}">{{ $cashbox->name }}</option>@endforeach</select></label>
                <label class="kok-field"><span class="kok-label">المبلغ المقبوض {{ $order->currency }}</span><input wire:model="codAmount" type="number" min="0.0001" step="0.0001" inputmode="decimal" class="kok-input"></label>
                @if($order->currency === 'SYP')<label class="kok-field"><span class="kok-label">فئة الليرة</span><select wire:model="codDenomination" class="kok-input"><option value="new">الليرة الجديدة</option><option value="old">الليرة القديمة</option></select></label>@endif
                @error('codTreasuryAccountId')<p class="text-sm text-red-600" role="alert">{{ $message }}</p>@enderror
                @error('codAmount')<p class="text-sm text-red-600" role="alert">{{ $message }}</p>@enderror
                <button type="button" wire:click="collectCod" wire:loading.attr="disabled" data-kok-confirm="هل استلم المتجر المبلغ المحدد فعلياً في الصندوق المختار؟" class="kok-btn kok-btn-primary">تأكيد القبض الفعلي</button>
            @endif
        </section>
    @endif

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1.35fr)_minmax(18rem,.65fr)]">
        <div class="space-y-6">
            <section class="kok-card p-5">
                <h2 class="font-black">بيانات التشغيل</h2>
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
                                        <button type="button" wire:click="verifyPayment({{ $attempt->id }})" data-kok-confirm="هل تحققت من وصول الدفعة فعلياً؟" class="kok-btn kok-btn-primary">تأكيد الدفعة</button>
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
                    @if($order->notes)<div><dt class="kok-muted">ملاحظات العميل على الطلب</dt><dd class="whitespace-pre-line">{{ $order->notes }}</dd></div>@endif
                    <div><dt class="kok-muted">مصدر الطلب</dt><dd>{{ $order->sourceLabel() }}</dd></div>
                    @if($order->internal_notes)<div><dt class="kok-muted">ملاحظة إدارية داخلية</dt><dd class="whitespace-pre-line">{{ $order->internal_notes }}</dd></div>@endif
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
