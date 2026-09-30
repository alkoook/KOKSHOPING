<div class="space-y-6">
    <x-page-header title="الإعدادات" description="إدارة إعدادات المنصة والمتجر العام من مكان واحد." />

    <form wire:submit="save" class="space-y-6">
        <section class="kok-card grid gap-4 p-5 md:grid-cols-3">
            <div class="md:col-span-3"><h2 class="font-black">الشركة والمالية</h2></div>
            <label class="kok-field"><span class="kok-label">اسم المتجر</span><input wire:model="storeName" class="kok-input">@error('storeName')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">العملة الافتراضية</span><input wire:model="currency" maxlength="3" dir="ltr" class="kok-input">@error('currency')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">اللغة الافتراضية</span><select wire:model="defaultLocale" class="kok-input"><option value="ar">العربية</option><option value="en">English</option></select></label>
        </section>

        <section class="kok-card grid gap-4 p-5 md:grid-cols-2">
            <div class="md:col-span-2"><h2 class="font-black">واجهة المتجر</h2><p class="mt-1 text-xs text-[var(--kok-muted)]">تظهر هذه النصوص علناً، لذلك لا تضع فيها مفاتيح أو بيانات سرية.</p></div>
            <label class="kok-field"><span class="kok-label">عنوان الواجهة</span><input wire:model="storefront.hero_headline" class="kok-input">@error('storefront.hero_headline')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">الشريط الإعلاني</span><input wire:model="storefront.announcement" class="kok-input"></label>
            <label class="kok-field md:col-span-2"><span class="kok-label">وصف الواجهة</span><textarea wire:model="storefront.hero_subtitle" rows="3" class="kok-input"></textarea></label>
            <label class="kok-field"><span class="kok-label">ملخص التوصيل</span><textarea wire:model="storefront.delivery_summary" rows="3" class="kok-input"></textarea></label>
            <label class="kok-field"><span class="kok-label">ملخص الثقة والخدمة</span><textarea wire:model="storefront.trust_summary" rows="3" class="kok-input"></textarea></label>
            <label class="kok-field md:col-span-2"><span class="kok-label">نص التذييل</span><textarea wire:model="storefront.footer_text" rows="2" class="kok-input"></textarea></label>
        </section>

        <section class="kok-card grid gap-4 p-5 md:grid-cols-2">
            <div class="md:col-span-2"><h2 class="font-black">التواصل والدفع</h2></div>
            <label class="kok-field"><span class="kok-label">هاتف التواصل</span><input wire:model="storefront.contact_phone" dir="ltr" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">عنوان التواصل</span><input wire:model="storefront.contact_address" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">وجهة التحويل في Sham Cash</span><input wire:model="storefront.sham_cash_destination" dir="ltr" class="kok-input"><small>إذا بقيت فارغة، يتوقف إنشاء الطلبات بوضوح.</small></label>
            <label class="kok-field"><span class="kok-label">تعليمات الدفع</span><textarea wire:model="storefront.sham_cash_instructions" rows="3" class="kok-input"></textarea></label>
        </section>

        <section class="kok-card grid gap-4 p-5 md:grid-cols-2">
            <div class="md:col-span-2"><h2 class="font-black">الظهور في محركات البحث</h2></div>
            <label class="kok-field"><span class="kok-label">عنوان SEO</span><input wire:model="storefront.seo_title" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">وصف SEO</span><textarea wire:model="storefront.seo_description" rows="2" class="kok-input"></textarea></label>
        </section>

        <section class="kok-card grid gap-4 p-5 md:grid-cols-2">
            <div class="md:col-span-2"><h2 class="font-black">صفحات المعلومات</h2><p class="mt-1 text-xs text-[var(--kok-muted)]">الصفحة الفارغة لا تظهر في روابط المتجر.</p></div>
            @foreach(['page_about' => 'من نحن', 'page_delivery' => 'معلومات التوصيل', 'page_returns' => 'سياسة الاستبدال والإرجاع', 'page_privacy' => 'سياسة الخصوصية', 'page_terms' => 'الشروط والأحكام', 'page_contact' => 'تواصل معنا'] as $field => $label)
                <label class="kok-field"><span class="kok-label">{{ $label }}</span><textarea wire:model="storefront.{{ $field }}" rows="6" class="kok-input"></textarea>@error('storefront.'.$field)<small class="text-red-600">{{ $message }}</small>@enderror</label>
            @endforeach
        </section>

        <section class="kok-card grid gap-4 p-5 md:grid-cols-2">
            <div class="md:col-span-2"><h2 class="font-black">ترقيم المستندات</h2><p class="text-xs text-[var(--kok-muted)]">بادئات قصيرة وثابتة؛ التفرد يفرضه فهرس قاعدة البيانات.</p></div>
            <label class="kok-field"><span class="kok-label">بادئة فواتير البيع</span><input wire:model="salesPrefix" dir="ltr" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">بادئة فواتير الشراء</span><input wire:model="purchasePrefix" dir="ltr" class="kok-input"></label>
        </section>

        <section class="kok-card grid gap-4 p-5 md:grid-cols-2">
            <div class="md:col-span-2"><h2 class="font-black">تفضيلات حسابي</h2></div>
            <label class="kok-field"><span class="kok-label">اللغة</span><select wire:model="preferredLocale" class="kok-input"><option value="ar">العربية</option><option value="en">English</option></select></label>
            <label class="kok-field"><span class="kok-label">المظهر</span><select wire:model="preferredTheme" x-on:change="localStorage.setItem('kok-theme', $event.target.value); document.documentElement.classList.toggle('dark', $event.target.value === 'dark' || ($event.target.value === 'system' && matchMedia('(prefers-color-scheme: dark)').matches))" class="kok-input"><option value="system">حسب النظام</option><option value="light">فاتح</option><option value="dark">داكن</option></select></label>
        </section>

        <div class="flex justify-end"><button class="kok-btn kok-btn-primary" wire:loading.attr="disabled">حفظ الإعدادات</button></div>
    </form>
</div>
