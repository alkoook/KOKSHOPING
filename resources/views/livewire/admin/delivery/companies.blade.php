<div class="space-y-5" dir="rtl">
    <x-page-header title="ذمم شركات التوصيل" description="التحصيل لدى الشركة لا يزيد خزينة المتجر؛ تزيد الخزينة فقط عند اعتماد المبلغ المستلم فعلياً."></x-page-header>

    @error('company') <p role="alert" class="text-red-600">{{ $message }}</p> @enderror
    @error('settlement') <p role="alert" class="text-red-600">{{ $message }}</p> @enderror

    @can('settings.manage')
        <form wire:submit="saveCompany" class="kok-card grid gap-3 p-5 md:grid-cols-[1fr_1fr_auto] md:items-end">
            <label class="kok-field"><span class="kok-label">اسم شركة التوصيل</span><input class="kok-input" wire:model="companyName" maxlength="120" required>@error('companyName')<span class="text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">طريقة الشحن التابعة لها</span><select class="kok-input" wire:model="shippingMethodId" required><option value="">اختر طريقة الشحن</option>@foreach($methods as $method)<option value="{{ $method->id }}">{{ $method->name }}@if($method->deliveryCompany) — {{ $method->deliveryCompany->name }}@endif</option>@endforeach</select>@error('shippingMethodId')<span class="text-red-600">{{ $message }}</span>@enderror</label>
            <button type="submit" class="kok-btn kok-btn-primary">ربط الشركة</button>
        </form>
    @endcan

    <section class="kok-card space-y-4 p-5">
        <label class="kok-field max-w-lg"><span class="kok-label">شركة التوصيل</span><select class="kok-input" wire:model.live="companyId"><option value="">اختر شركة لعرض ذممها</option>@foreach($companies as $company)<option value="{{ $company->id }}">{{ $company->name }}</option>@endforeach</select></label>
        @if($companyId !== '')
            <div class="flex flex-wrap gap-3">
                @forelse($balances as $currency => $balance)
                    <p class="rounded-lg border px-4 py-3"><span class="block text-sm">المتبقي للتحصيل — {{ $currency }}</span><strong class="tabular-nums">{{ $balance }}</strong></p>
                @empty
                    <p>لا توجد ذمم مفتوحة لهذه الشركة.</p>
                @endforelse
            </div>
        @endif
    </section>

    @if($companyId !== '' && $collections->isNotEmpty())
        @can('delivery.settle')
            <form wire:submit="settle" class="kok-card space-y-4 p-5">
                <h2 class="text-lg font-bold">تسجيل تسوية فعلية</h2>
                <p class="text-sm">يمكن توزيع مبلغ واحد على عدة طلبات، جزئياً أو بالكامل. المبالغ المخصصة أدناه بوحدة العملة الجديدة عند SYP.</p>
                <div class="grid gap-3 md:grid-cols-2">
                    <label class="kok-field"><span class="kok-label">الخزينة المستقبلة</span><select class="kok-input" wire:model="treasuryId" required><option value="">اختر خزينة المتجر</option>@foreach($treasuries as $treasury)<option value="{{ $treasury->id }}">{{ $treasury->name }} — {{ $treasury->currency_code }}</option>@endforeach</select>@error('treasuryId')<span class="text-red-600">{{ $message }}</span>@enderror</label>
                    <label class="kok-field"><span class="kok-label">المبلغ المستلم فعلياً</span><input class="kok-input" wire:model="amount" type="number" min="0.0001" step="0.0001" required>@error('amount')<span class="text-red-600">{{ $message }}</span>@enderror</label>
                    <label class="kok-field"><span class="kok-label">فئة الليرة، إذا كانت الخزينة SYP</span><select class="kok-input" wire:model="denomination"><option value="">لا ينطبق</option><option value="new">الليرة الجديدة</option><option value="old">الليرة القديمة</option></select></label>
                    <label class="kok-field"><span class="kok-label">مرجع الاستلام</span><input class="kok-input" wire:model="reference" maxlength="255" required>@error('reference')<span class="text-red-600">{{ $message }}</span>@enderror</label>
                    <label class="kok-field"><span class="kok-label">أجر التوصيل المخصوم، إن وجد</span><input class="kok-input" wire:model="feeAmount" type="number" min="0" step="0.0001"><span class="text-xs">يُرحّل كمصروف مستقل ولا يُخصم نقداً من الخزينة.</span></label>
                    <label class="kok-field"><span class="kok-label">تصنيف أجر التوصيل</span><select class="kok-input" wire:model="feeCategoryId"><option value="">لا يوجد أجر</option>@foreach($feeCategories as $category)<option value="{{ $category->id }}">{{ $category->name }}</option>@endforeach</select></label>
                </div>
                <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="border-b"><th class="p-2 text-start">الطلب</th><th class="p-2 text-start">العملة</th><th class="p-2 text-start">المتبقي</th><th class="p-2 text-start">المبلغ المخصص</th></tr></thead><tbody>@foreach($collections as $collection)<tr wire:key="company-collection-{{ $collection->id }}" class="border-b"><td class="p-2"><a class="underline" href="{{ route('admin.orders.show', $collection->order_id) }}">{{ $collection->order->order_number }}</a></td><td class="p-2">{{ $collection->currency_code }}</td><td class="p-2 tabular-nums">{{ $collection->companyOpenItem->outstanding_amount }}</td><td class="p-2"><input class="kok-input w-36" type="number" step="0.0001" min="0" max="{{ $collection->companyOpenItem->outstanding_amount }}" wire:model="allocations.{{ $collection->id }}" aria-label="المبلغ المخصص للطلب {{ $collection->order->order_number }}"></td></tr>@endforeach</tbody></table></div>
                @error('allocations')<p role="alert" class="text-red-600">{{ $message }}</p>@enderror
                <button class="kok-btn kok-btn-primary" type="submit" data-kok-confirm="هل تؤكد استلام المبلغ فعلياً وتخصيصه للطلبات المحددة؟">اعتماد التسوية</button>
            </form>
        @endcan
    @endif

    @if($companyId !== '' && $settlements->isNotEmpty())
        <section class="kok-card space-y-2 p-5"><h2 class="text-lg font-bold">التسويات الأخيرة</h2>@foreach($settlements as $settlement)<p class="border-b py-2 text-sm">{{ $settlement->reference }} — نقد مستلم <span class="tabular-nums">{{ $settlement->original_amount }} {{ $settlement->currency_code }}</span>@if(bccomp((string) $settlement->fee_original_amount, '0', 4) > 0) — أجر موثق <span class="tabular-nums">{{ $settlement->fee_original_amount }} {{ $settlement->currency_code }}</span>@endif — {{ $settlement->created_at->format('Y-m-d H:i') }}</p>@endforeach</section>
    @endif
</div>
