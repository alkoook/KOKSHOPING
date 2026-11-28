<div class="space-y-6">
    <x-page-header title="إدارة التجار والإعلانات" description="ملفات المعلنين الخارجيين وحالاتهم، دون منحهم حسابات دخول أو وصول إداري.">
        <div class="flex gap-2"><a href="{{ route('admin.merchant-plans.index') }}" wire:navigate class="kok-btn kok-btn-secondary">الخطط</a><a href="{{ route('admin.merchant-subscriptions.index') }}" wire:navigate class="kok-btn kok-btn-secondary">الاشتراكات</a><button wire:click="create" class="kok-btn kok-btn-primary">تاجر جديد</button></div>
    </x-page-header>

    @if($showForm)
        <form wire:submit="save" class="kok-card grid gap-4 p-5 md:grid-cols-2 xl:grid-cols-4">
            <div class="flex items-center justify-between md:col-span-2 xl:col-span-4"><h2 class="font-black">{{ $editingId ? 'تعديل التاجر' : 'إنشاء تاجر' }}</h2><button type="button" wire:click="$set('showForm', false)" class="text-sm text-[var(--kok-muted)]">إغلاق</button></div>
            <label class="kok-field"><span class="kok-label">الاسم التجاري *</span><input wire:model="businessName" class="kok-input">@error('businessName')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">الرابط العام *</span><input wire:model="slug" dir="ltr" class="kok-input">@error('slug')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">فئة النشاط *</span><input wire:model="businessCategory" class="kok-input">@error('businessCategory')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">المحافظة *</span><input wire:model="governorate" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">المدينة / المنطقة *</span><input wire:model="cityArea" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">الهاتف *</span><input wire:model="phone" dir="ltr" class="kok-input">@error('phone')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">واتساب</span><input wire:model="whatsapp" dir="ltr" class="kok-input">@error('whatsapp')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">العنوان</span><input wire:model="address" class="kok-input"></label>
            <label class="kok-field md:col-span-2"><span class="kok-label">الوصف</span><textarea wire:model="description" rows="3" class="kok-input"></textarea></label>
            <label class="kok-field md:col-span-2"><span class="kok-label">ساعات العمل</span><textarea wire:model="businessHours" rows="3" class="kok-input" placeholder="مثال: السبت–الخميس 09:00–18:00"></textarea></label>
            <label class="kok-field"><span class="kok-label">الشعار (JPG/PNG/WebP)</span><input type="file" wire:model="logo" accept="image/jpeg,image/png,image/webp" class="kok-input">@error('logo')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">صورة الغلاف</span><input type="file" wire:model="cover" accept="image/jpeg,image/png,image/webp" class="kok-input">@error('cover')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <div class="flex gap-2 md:col-span-2 xl:col-span-4"><button class="kok-btn kok-btn-primary" wire:loading.attr="disabled">حفظ</button><button type="button" wire:click="$set('showForm', false)" class="kok-btn kok-btn-secondary">إلغاء</button></div>
        </form>
    @endif

    <div class="kok-card grid gap-3 p-4 md:grid-cols-[1fr_14rem]"><input type="search" wire:model.live.debounce.350ms="search" class="kok-input" placeholder="الاسم أو الهاتف أو الرابط…"><select wire:model.live="statusFilter" class="kok-input"><option value="">كل الحالات</option>@foreach($statuses as $status)<option value="{{ $status->value }}">{{ $status->value }}</option>@endforeach</select></div>
    <div class="kok-table-wrap"><table class="kok-table"><thead><tr><th>التاجر</th><th>النشاط والموقع</th><th>الاتصال</th><th>الاشتراكات</th><th>الحالة</th><th></th></tr></thead><tbody>
        @forelse($merchants as $merchant)<tr wire:key="merchant-{{ $merchant->id }}"><td><p class="font-extrabold">{{ $merchant->business_name }}</p><p dir="ltr" class="text-xs text-[var(--kok-muted)]">/{{ $merchant->slug }}</p></td><td>{{ $merchant->business_category }}<p class="text-xs text-[var(--kok-muted)]">{{ $merchant->governorate }}، {{ $merchant->city_area }}</p></td><td dir="ltr">{{ $merchant->phone }}</td><td>{{ $merchant->subscriptions_count }}</td><td><span class="kok-badge">{{ $merchant->status->value }}</span></td><td><div class="flex flex-wrap justify-end gap-2"><a href="{{ route('admin.merchants.show', $merchant) }}" wire:navigate class="kok-btn kok-btn-secondary">الملف</a><button wire:click="edit({{ $merchant->id }})" class="kok-btn kok-btn-secondary">تعديل</button>@if($merchant->status->value !== 'active')<button wire:click="changeStatus({{ $merchant->id }}, 'active')" wire:confirm="تفعيل هذا التاجر؟" class="kok-btn kok-btn-secondary">تفعيل</button>@endif @if($merchant->status->value === 'active')<button wire:click="changeStatus({{ $merchant->id }}, 'suspended')" wire:confirm="إيقاف هذا التاجر؟" class="kok-btn kok-btn-danger">إيقاف</button>@endif @if($merchant->status->value !== 'archived')<button wire:click="changeStatus({{ $merchant->id }}, 'archived')" wire:confirm="أرشفة التاجر مع الحفاظ على سجله؟" class="kok-btn kok-btn-danger">أرشفة</button>@endif</div></td></tr>
        @empty<tr><td colspan="6"><x-empty-state title="لا يوجد تجار" description="أنشئ أول ملف معلن خارجي عند الحاجة."/></td></tr>@endforelse
    </tbody></table></div>{{ $merchants->links() }}
</div>
