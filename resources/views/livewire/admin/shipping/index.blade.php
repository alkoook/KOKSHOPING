<div class="space-y-6" dir="rtl">
    <x-page-header title="طرق الشحن ومناطق التوصيل" description="الأسعار المحفوظة هنا تُستخدم للطلبات الجديدة فقط؛ تبقى رسوم الطلبات السابقة ثابتة."></x-page-header>
    @error('shipping')<p class="text-sm text-red-600" role="alert">{{ $message }}</p>@enderror

    <div class="grid gap-6 xl:grid-cols-2">
        <form wire:submit="saveMethod" class="kok-card space-y-4 p-5">
            <h2 class="text-lg font-bold">{{ $methodId ? 'تعديل طريقة الشحن' : 'إضافة طريقة شحن' }}</h2>
            <label class="kok-field"><span class="kok-label">الاسم *</span><input wire:model="methodName" class="kok-input" required>@error('methodName')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">شحن مجاني عند بلوغ عدد القطع</span><input wire:model="freeQuantityThreshold" type="number" min="1" class="kok-input" placeholder="بدون حد">@error('freeQuantityThreshold')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="flex min-h-11 items-center gap-2"><input type="checkbox" wire:model="methodActive"> <span>الطريقة مفعّلة</span></label>
            <div class="flex gap-2"><button class="kok-btn kok-btn-primary">حفظ الطريقة</button>@if($methodId)<button type="button" class="kok-btn kok-btn-secondary" wire:click="newMethod">إضافة طريقة جديدة</button>@endif</div>
        </form>

        <form wire:submit="saveArea" class="kok-card space-y-4 p-5">
            <h2 class="text-lg font-bold">{{ $areaId ? 'تعديل منطقة التوصيل' : 'إضافة منطقة توصيل' }}</h2>
            <label class="kok-field"><span class="kok-label">طريقة الشحن *</span><select wire:model="areaMethodId" class="kok-input" required><option value="">اختر الطريقة</option>@foreach($methods as $method)<option value="{{ $method->id }}">{{ $method->name }}</option>@endforeach</select>@error('areaMethodId')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">اسم المنطقة *</span><input wire:model="areaName" class="kok-input" required>@error('areaName')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">الرسوم *</span><input wire:model="areaPrice" type="number" min="0" step="0.0001" class="kok-input" required>@error('areaPrice')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">عملة الرسوم *</span><select wire:model="areaCurrency" class="kok-input" required>@foreach($currencies as $currency)<option value="{{ $currency->code }}">{{ $currency->name }} ({{ $currency->code }})</option>@endforeach</select>@error('areaCurrency')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="flex min-h-11 items-center gap-2"><input type="checkbox" wire:model="areaActive"> <span>المنطقة مفعّلة</span></label>
            <div class="flex gap-2"><button class="kok-btn kok-btn-primary">حفظ المنطقة</button>@if($areaId)<button type="button" class="kok-btn kok-btn-secondary" wire:click="newArea">إضافة منطقة جديدة</button>@endif</div>
        </form>
    </div>

    @foreach($methods as $method)
        <section class="kok-card p-5" wire:key="shipping-method-{{ $method->id }}">
            <div class="flex flex-wrap items-center justify-between gap-3"><div><h2 class="text-lg font-bold">{{ $method->name }}</h2><p class="text-sm">{{ $method->is_active ? 'مفعّلة' : 'متوقفة' }} · {{ $method->free_quantity_threshold ? 'مجاني من '.$method->free_quantity_threshold.' قطع' : 'لا يوجد حد للشحن المجاني' }}</p></div><div class="flex gap-2"><button type="button" class="kok-btn kok-btn-secondary" wire:click="editMethod({{ $method->id }})">تعديل الطريقة</button><button type="button" class="kok-btn kok-btn-danger" wire:click="deleteMethod({{ $method->id }})" data-kok-confirm="حذف طريقة الشحن غير المستخدمة؟">حذف</button></div></div>
            <div class="mt-4 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">@forelse($method->areas as $area)<div class="flex items-center justify-between gap-3 border p-3"><div><strong>{{ $area->name }}</strong><p class="text-sm">{{ number_format((float) $area->price, 2) }} {{ $area->currency_code }} · {{ $area->is_active ? 'مفعّلة' : 'متوقفة' }}</p></div><div class="flex gap-2"><button type="button" class="kok-btn kok-btn-secondary" wire:click="editArea({{ $area->id }})">تعديل</button><button type="button" class="kok-btn kok-btn-danger" wire:click="deleteArea({{ $area->id }})" data-kok-confirm="حذف منطقة التوصيل غير المستخدمة؟">حذف</button></div></div>@empty<p>لا توجد مناطق بعد.</p>@endforelse</div>
        </section>
    @endforeach
</div>
