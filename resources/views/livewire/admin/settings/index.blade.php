<div class="admin-settings-page space-y-6">
    <x-page-header title="الإعدادات" description="إدارة إعدادات المنصة والمتجر العام من مكان واحد." />

    <nav class="admin-settings-tabs kok-card flex gap-2 p-2" aria-label="أقسام الإعدادات" x-data="{ active: 'general', go(id) { this.active = id; document.getElementById(id)?.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth', block: 'start' }) }, sync() { const sections = [...document.querySelectorAll('.admin-settings-page section[id]')]; this.active = [...sections].reverse().find(section => section.getBoundingClientRect().top <= 165)?.id || 'general' } }" x-on:scroll.window.throttle.100ms="sync()" x-init="sync()">
        @foreach(['general' => 'عام', 'storefront' => 'واجهة المتجر', 'branding' => 'الهوية', 'payments' => 'المدفوعات', 'social' => 'التواصل الاجتماعي', 'notifications' => 'الإشعارات', 'telegram-settings' => 'Telegram', 'printing' => 'الفواتير والطباعة', 'marketing' => 'التسويق'] as $anchor => $label)
            <button type="button" class="kok-btn kok-btn-secondary text-xs" x-on:click="go(@js($anchor))" x-bind:class="{ 'is-active': active === @js($anchor) }" x-bind:aria-current="active === @js($anchor) ? 'location' : null">{{ $label }}</button>
        @endforeach
    </nav>
    <form wire:submit="save" class="space-y-6">
        <section id="general" class="kok-card grid gap-4 p-5 md:grid-cols-2">
            <div class="md:col-span-2"><h2 class="font-black">الإعدادات العامة والمالية</h2></div>
            <label class="kok-field"><span class="kok-label">العملة الافتراضية</span><input wire:model="currency" maxlength="3" dir="ltr" class="kok-input">@error('currency')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">اللغة الافتراضية</span><select wire:model="defaultLocale" class="kok-input"><option value="ar">العربية</option><option value="en">English</option></select></label>
        </section>

        <section id="branding" class="kok-card grid gap-4 p-5 md:grid-cols-2">
            <div class="md:col-span-2">
                <h2 class="font-black">هوية العلامة التجارية</h2>
                <p class="mt-1 text-xs text-[var(--kok-muted)]">معاينة الملفات والصور المختارة غير محفوظة حتى الضغط على زر الحفظ.</p>
            </div>
            <label class="kok-field"><span class="kok-label">اسم العلامة بالعربية</span><input wire:model="brand.name_ar" class="kok-input">@error('brand.name_ar')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">اسم العلامة بالإنجليزية</span><input wire:model="storeName" dir="ltr" class="kok-input">@error('storeName')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">الشعار بالعربية</span><input wire:model="brand.slogan_ar" class="kok-input"></label>
            <label class="kok-field md:col-span-2"><span class="kok-label">وصف المتجر</span><textarea wire:model="brand.description" rows="3" class="kok-input"></textarea></label>

            @php
                $brandAssets = [
                    ['key' => 'primaryLogo', 'property' => 'primaryLogoUpload', 'title' => 'الشعار الأساسي (PNG شفاف)', 'accept' => 'image/png'],
                    ['key' => 'darkLogo', 'property' => 'darkLogoUpload', 'title' => 'شعار الوضع الداكن', 'accept' => 'image/png,image/jpeg,image/webp'],
                    ['key' => 'icon', 'property' => 'brandIconUpload', 'title' => 'أيقونة مربعة للعلامة', 'accept' => 'image/png,image/jpeg,image/webp'],
                    ['key' => 'favicon', 'property' => 'faviconUpload', 'title' => 'أيقونة المتصفح (PNG)', 'accept' => 'image/png'],
                    ['key' => 'ogImage', 'property' => 'openGraphImageUpload', 'title' => 'صورة المشاركة الاجتماعية', 'accept' => 'image/png,image/jpeg,image/webp'],
                ];
            @endphp
            @foreach($brandAssets as $asset)
                <div class="kok-field rounded-xl border border-[var(--kok-border)] p-3">
                    <span class="kok-label">{{ $asset['title'] }}</span>
                    <div class="flex min-h-24 items-center justify-center rounded-lg bg-[var(--kok-surface-2)] p-3">
                        @if($this->{$asset['property']})
                            <img src="{{ $this->{$asset['property']}->temporaryUrl() }}" alt="معاينة {{ $asset['title'] }}" class="max-h-20 max-w-full object-contain">
                        @elseif($assetPreviews[$asset['key']])
                            <img src="{{ $assetPreviews[$asset['key']] }}" alt="{{ $asset['title'] }} الحالية" class="max-h-20 max-w-full object-contain">
                        @else
                            <span class="text-xs text-[var(--kok-muted)]">لا توجد صورة محفوظة</span>
                        @endif
                    </div>
                    <input type="file" wire:model="{{ $asset['property'] }}" accept="{{ $asset['accept'] }}" class="kok-input text-xs" aria-label="{{ $asset['title'] }}">
                    @error($asset['property'])<small class="text-red-600">{{ $message }}</small>@enderror
                    @if($assetPreviews[$asset['key']] && ! $this->{$asset['property']})
                        <button type="button" wire:click="removeAsset('{{ $asset['key'] }}')" class="text-xs font-bold text-red-600">إزالة الصورة المحفوظة</button>
                    @endif
                </div>
            @endforeach

            <div class="md:col-span-2"><h3 class="font-bold">ألوان العلامة التجارية</h3><p class="mt-1 text-xs text-[var(--kok-muted)]">تُقبل قيم HEX سداسية فقط، وتُستخدم في عناصر المتجر العامة.</p></div>
            @foreach(['color_primary' => 'النيلي الأساسي', 'color_blue' => 'الأزرق الحديث', 'color_navy' => 'الكحلي العميق', 'color_light_indigo' => 'نيلي فاتح', 'color_white' => 'الأبيض'] as $colorField => $colorLabel)
                <label class="kok-field"><span class="kok-label">{{ $colorLabel }}</span><div class="flex gap-2"><input type="color" wire:model="brand.{{ $colorField }}" class="h-11 w-14 rounded-lg border border-[var(--kok-border)] bg-transparent p-1"><input wire:model="brand.{{ $colorField }}" dir="ltr" class="kok-input font-mono uppercase">@error('brand.'.$colorField)<small class="text-red-600">{{ $message }}</small>@enderror</div></label>
            @endforeach
        </section>

        <section id="storefront" class="kok-card grid gap-4 p-5 md:grid-cols-2">
            <div class="md:col-span-2"><h2 class="font-black">معلومات المتجر</h2><p class="mt-1 text-xs text-[var(--kok-muted)]">تظهر بيانات التواصل والموقع في تذييل المتجر؛ رقم التسجيل يبقى محفوظاً ضمن إعدادات الإدارة.</p></div>
            <label class="kok-field"><span class="kok-label">الاسم القانوني / التجاري</span><input wire:model="storeInfo.legal_name" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">هاتف التواصل</span><input wire:model="storeInfo.phone" dir="ltr" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">رقم واتساب</span><input wire:model="storeInfo.whatsapp" dir="ltr" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">البريد الإلكتروني</span><input wire:model="storeInfo.email" type="email" dir="ltr" class="kok-input">@error('storeInfo.email')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">الدولة</span><input wire:model="storeInfo.country" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">المدينة</span><input wire:model="storeInfo.city" class="kok-input"></label>
            <label class="kok-field md:col-span-2"><span class="kok-label">العنوان الكامل</span><input wire:model="storeInfo.address" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">ساعات العمل</span><textarea wire:model="storeInfo.working_hours" rows="2" class="kok-input"></textarea></label>
            <label class="kok-field"><span class="kok-label">رقم التسجيل الضريبي أو التجاري (اختياري)</span><input wire:model="storeInfo.registration_number" dir="ltr" class="kok-input"></label>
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

        <section id="payments" class="kok-card grid gap-4 p-5 md:grid-cols-2">
            <div class="md:col-span-2"><h2 class="font-black">تعليمات الدفع</h2></div>
            <label class="kok-field"><span class="kok-label">استقبال دفعات شام كاش</span><select wire:model="storefront.sham_cash_enabled" class="kok-input"><option value="1">مفعّل</option><option value="0">معطّل</option></select>@error('storefront.sham_cash_enabled')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">الدفع عند التسليم</span><select wire:model="storefront.cod_enabled" class="kok-input"><option value="1">مفعّل عند تهيئة صندوق متجر</option><option value="0">معطّل</option></select>@error('storefront.cod_enabled')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">وجهة التحويل في Sham Cash</span><input wire:model="storefront.sham_cash_destination" dir="ltr" class="kok-input"><small>إذا بقيت فارغة، يتوقف إنشاء الطلبات بوضوح.</small></label>
            <label class="kok-field"><span class="kok-label">خزينة ShamCash (USD)</span><select wire:model="storefront.sham_cash_treasury_account_id_usd" class="kok-input"><option value="">اختر الخزينة</option>@foreach($treasuryAccounts->where('currency_code', 'USD') as $account)<option value="{{ $account->id }}">{{ $account->name }} — {{ $account->ledgerAccount?->code }}</option>@endforeach</select>@error('storefront.sham_cash_treasury_account_id_usd')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">خزينة ShamCash (SYP)</span><select wire:model="storefront.sham_cash_treasury_account_id_syp" class="kok-input"><option value="">اختر الخزينة</option>@foreach($treasuryAccounts->where('currency_code', 'SYP') as $account)<option value="{{ $account->id }}">{{ $account->name }} — {{ $account->ledgerAccount?->code }}</option>@endforeach</select>@error('storefront.sham_cash_treasury_account_id_syp')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">حساب Customer Advances</span><select wire:model="storefront.customer_advances_account_id" class="kok-input"><option value="">اختر الحساب</option>@foreach($customerAdvanceAccounts as $account)<option value="{{ $account->id }}">{{ $account->code }} — {{ $account->name }}</option>@endforeach</select>@error('storefront.customer_advances_account_id')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">تعليمات الدفع</span><textarea wire:model="storefront.sham_cash_instructions" rows="3" class="kok-input"></textarea></label>
            @foreach(['Usd' => 'USD', 'Syp' => 'SYP'] as $suffix => $currencyCode)
                @php $assetName = 'shamCashQr'.$suffix; @endphp
                <div class="kok-field space-y-2">
                    <span class="kok-label">رمز دفع شام كاش {{ $currencyCode }}</span>
                    @if($assetPreviews[$assetName])<img src="{{ $assetPreviews[$assetName] }}" alt="رمز دفع شام كاش {{ $currencyCode }}" class="max-h-40 w-auto max-w-full object-contain" loading="lazy">@endif
                    <input type="file" wire:model="{{ $assetName }}Upload" accept="image/png,image/jpeg,image/webp" class="kok-input">
                    @error($assetName.'Upload')<small class="text-red-600">{{ $message }}</small>@enderror
                    @if($assetPreviews[$assetName])<button type="button" wire:click="removeAsset('{{ $assetName }}')" data-kok-confirm="هل تريد حذف رمز الدفع {{ $currencyCode }}؟" class="kok-btn kok-btn-secondary">حذف الرمز</button>@endif
                </div>
            @endforeach
        </section>

        <section class="kok-card grid gap-4 p-5 md:grid-cols-2" aria-label="إعدادات التحصيل التلقائي">
            <div class="md:col-span-2"><h2 class="font-black">إعدادات التحصيل التلقائي</h2><p class="kok-muted text-sm">تأكيد التسليم يؤكد قبض المتبقي. تحصيل شركة التوصيل يبقى في ذمتها حتى التحويل الفعلي.</p></div>
            @foreach(['syp' => 'بالليرة السورية', 'usd' => 'بالدولار'] as $code => $label)
                <label class="kok-field"><span class="kok-label">خزينة التحصيل الافتراضية {{ $label }}</span><select wire:model="storefront.collection_treasury_{{ $code }}" class="kok-input"><option value="">اختر الخزينة</option>@foreach($treasuryAccounts->where('currency_code', strtoupper($code))->whereIn('type', [\App\Enums\TreasuryAccountType::Cashbox, \App\Enums\TreasuryAccountType::Wallet, \App\Enums\TreasuryAccountType::Bank]) as $account)<option value="{{ $account->id }}">{{ $account->name }}</option>@endforeach</select>@error('storefront.collection_treasury_'.$code)<small class="text-red-600">{{ $message }}</small>@enderror</label>
            @endforeach
            <label class="kok-field"><span class="kok-label">طريقة التحصيل الافتراضية</span><select wire:model="storefront.collection_method" class="kok-input">@foreach([\App\Enums\PaymentMethod::Cash, \App\Enums\PaymentMethod::ShamCash, \App\Enums\PaymentMethod::Wallet, \App\Enums\PaymentMethod::BankTransfer, \App\Enums\PaymentMethod::Card] as $method)<option value="{{ $method->value }}">{{ $method->label() }}</option>@endforeach</select>@error('storefront.collection_method')<small class="text-red-600">{{ $message }}</small>@enderror</label>
        </section>

        <section id="marketing" class="kok-card grid gap-4 p-5 md:grid-cols-2">
            <div class="md:col-span-2"><h2 class="font-black">الظهور في محركات البحث</h2></div>
            <label class="kok-field"><span class="kok-label">عنوان SEO</span><input wire:model="storefront.seo_title" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">وصف SEO</span><textarea wire:model="storefront.seo_description" rows="2" class="kok-input"></textarea></label>
            <label class="kok-field md:col-span-2"><span class="kok-label">معرّف Meta Pixel</span><input wire:model="storefront.meta_pixel_id" type="text" inputmode="numeric" pattern="[0-9]{10,20}" maxlength="20" dir="ltr" class="kok-input"><small>اختياري: من 10 إلى 20 رقماً. اتركه فارغاً لإيقاف التتبع. لا تضع Access Token أو أي سر هنا.</small>@error('storefront.meta_pixel_id')<small class="text-red-600">{{ $message }}</small>@enderror</label>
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
            <label class="kok-field"><span class="kok-label">المظهر</span><select wire:model="preferredTheme" x-on:change="window.KokTheme.setMode($event.target.value)" class="kok-input"><option value="system">حسب النظام</option><option value="light">فاتح</option><option value="dark">داكن</option></select></label>
        </section>

        <section id="printing" class="kok-card grid gap-4 p-5 md:grid-cols-2">
            <div class="md:col-span-2">
                <h2 class="font-black">إعدادات الفواتير والطباعة الحرارية</h2>
                <p class="mt-1 text-xs text-[var(--kok-muted)]">تُحفظ هوية البائع وتنسيق المستند كلقطة ثابتة عند اعتماد الفاتورة. التغييرات لا تعدّل الفواتير المعتمدة سابقاً.</p>
            </div>
            <label class="kok-field"><span class="kok-label">اسم البائع على الفاتورة</span><input wire:model="invoiceSettings.seller_name" class="kok-input" placeholder="يستخدم الاسم التجاري عند تركه فارغاً"></label>
            <label class="kok-field"><span class="kok-label">رقم الهاتف</span><input wire:model="invoiceSettings.seller_phone" dir="ltr" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">البريد الإلكتروني</span><input wire:model="invoiceSettings.seller_email" type="email" dir="ltr" class="kok-input">@error('invoiceSettings.seller_email')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">رقم التسجيل الضريبي / التجاري</span><input wire:model="invoiceSettings.seller_registration" dir="ltr" class="kok-input"></label>
            <label class="kok-field md:col-span-2"><span class="kok-label">عنوان البائع</span><textarea wire:model="invoiceSettings.seller_address" rows="2" class="kok-input" placeholder="يستخدم عنوان المتجر عند تركه فارغاً"></textarea></label>

            @php
                $invoiceAssets = [
                    ['key' => 'logo', 'property' => 'invoiceLogoUpload', 'title' => 'شعار الفاتورة (افتراضياً شعار المتجر)', 'accept' => 'image/png,image/jpeg,image/webp'],
                    ['key' => 'alternate-logo', 'property' => 'invoiceAlternateLogoUpload', 'title' => 'شعار بديل', 'accept' => 'image/png,image/jpeg,image/webp'],
                    ['key' => 'signature', 'property' => 'invoiceSignatureUpload', 'title' => 'التوقيع', 'accept' => 'image/png,image/jpeg,image/webp'],
                    ['key' => 'stamp', 'property' => 'invoiceStampUpload', 'title' => 'الختم', 'accept' => 'image/png,image/jpeg,image/webp'],
                ];
            @endphp
            @foreach($invoiceAssets as $asset)
                <div class="kok-field rounded-xl border border-[var(--kok-border)] p-3">
                    <span class="kok-label">{{ $asset['title'] }}</span>
                    <div class="flex min-h-20 items-center justify-center rounded-lg bg-[var(--kok-surface-2)] p-3">
                        @if($this->{$asset['property']})
                            <img src="{{ $this->{$asset['property']}->temporaryUrl() }}" alt="معاينة {{ $asset['title'] }}" class="max-h-16 max-w-full object-contain">
                        @elseif($asset['key'] === 'logo' && $assetPreviews['primaryLogo'])
                            <img src="{{ $assetPreviews['primaryLogo'] }}" alt="{{ $asset['title'] }}" class="max-h-16 max-w-full object-contain">
                        @elseif($invoiceAssetAvailable[$asset['key']])
                            <img src="{{ $invoiceAssetPreviews[$asset['key']] }}" alt="{{ $asset['title'] }}" class="max-h-16 max-w-full object-contain">
                        @else
                            <span class="text-xs text-[var(--kok-muted)]">لا يوجد ملف محفوظ</span>
                        @endif
                    </div>
                    <input type="file" wire:model="{{ $asset['property'] }}" accept="{{ $asset['accept'] }}" class="kok-input text-xs" aria-label="{{ $asset['title'] }}">
                    @error($asset['property'])<small class="text-red-600">{{ $message }}</small>@enderror
                    @if($invoiceAssetAvailable[$asset['key']] && ! $this->{$asset['property']})
                        <button type="button" wire:click="removeInvoiceAsset('{{ $asset['key'] }}')" class="text-xs font-bold text-red-600">إزالة الملف الحالي</button>
                    @endif
                </div>
            @endforeach

            <label class="kok-field md:col-span-2"><span class="kok-label">تذييل الفاتورة</span><textarea wire:model="invoiceSettings.footer" rows="2" class="kok-input"></textarea></label>
            <label class="kok-field md:col-span-2"><span class="kok-label">الشروط والملاحظات</span><textarea wire:model="invoiceSettings.terms" rows="3" class="kok-input"></textarea></label>
            <label class="kok-field"><span class="kok-label">تنسيق التاريخ</span><select wire:model="invoiceSettings.date_format" class="kok-input"><option value="Y-m-d">YYYY-MM-DD</option><option value="d/m/Y">DD/MM/YYYY</option><option value="d-m-Y">DD-MM-YYYY</option></select></label>
            <label class="kok-field"><span class="kok-label">تنسيق الأرقام</span><select wire:model="invoiceSettings.number_format" class="kok-input"><option value="western">123,456.78</option><option value="arabic">١٢٣٬٤٥٦٫٧٨</option></select></label>
            <div class="md:col-span-2"><h3 class="font-bold">الطباعة الحرارية</h3><p class="text-xs text-[var(--kok-muted)]">تُطبق على فواتير البيع والشراء. عاين فاتورة من صفحة التفاصيل بعد الحفظ.</p></div>
            <label class="kok-field"><span class="kok-label">عرض الورق</span><select wire:model="invoiceSettings.thermal_width" class="kok-input"><option value="80">80 مم</option><option value="72">72 مم</option><option value="58">58 مم</option></select></label>
            <label class="kok-field"><span class="kok-label">عرض المحتوى (مم)</span><input type="number" min="40" max="80" wire:model="invoiceSettings.thermal_content_width" class="kok-input">@error('invoiceSettings.thermal_content_width')<small class="text-red-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">الهامش (مم)</span><input type="number" min="0" max="9" wire:model="invoiceSettings.thermal_margin" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">حجم الخط (نقطة)</span><input type="number" min="8" max="14" wire:model="invoiceSettings.thermal_font_size" class="kok-input"></label>
            <div class="md:col-span-2 rounded-xl border border-[var(--kok-border)] bg-[var(--kok-surface-2)] p-4" x-data="{ width: $wire.entangle('invoiceSettings.thermal_width'), fontSize: $wire.entangle('invoiceSettings.thermal_font_size') }"><p class="mb-3 text-xs font-bold">معاينة تقريبية لمقاس الإيصال — البيانات تجريبية</p><div class="mx-auto max-w-full bg-white p-3 text-black shadow-md" x-bind:style="`width: ${width}mm; font-size: ${fontSize}pt`" dir="rtl"><h3 class="border-b border-dashed border-black pb-2 text-center font-black">{{ $brand['name_ar'] }}</h3><p class="py-2 text-center">فاتورة تجريبية</p><div class="flex justify-between border-t border-dashed border-black py-2"><span>صنف تجريبي × 1</span><span>10.00</span></div><div class="flex justify-between border-t border-black pt-2 font-black"><span>الإجمالي</span><span>10.00</span></div></div></div>
            @foreach(['show_logo' => 'إظهار الشعار', 'show_seller' => 'إظهار بيانات البائع', 'show_customer' => 'إظهار بيانات العميل / المورد', 'show_tax_registration' => 'إظهار رقم التسجيل', 'show_signature_stamp' => 'إظهار التوقيع والختم'] as $key => $label)
                <label class="flex items-center gap-3 rounded-xl border border-[var(--kok-border)] p-3 text-sm"><input type="checkbox" value="1" wire:model="invoiceSettings.{{ $key }}" class="rounded border-[var(--kok-border)] text-indigo-600 focus:ring-indigo-500"><span>{{ $label }}</span></label>
            @endforeach
        </section>

        <section id="social" class="kok-card space-y-5 p-5" aria-labelledby="social-settings-title">
            <div><h2 id="social-settings-title" class="font-black">التواصل الاجتماعي</h2><p class="mt-1 text-sm text-[var(--kok-muted)]">تظهر الروابط المفعّلة والمهيأة فقط في تذييل المتجر.</p></div>
            <div class="grid gap-4 md:grid-cols-2">
                @foreach(['facebook' => 'Facebook', 'instagram' => 'Instagram', 'telegram' => 'Telegram', 'whatsapp' => 'WhatsApp', 'x' => 'X', 'tiktok' => 'TikTok', 'youtube' => 'YouTube'] as $platform => $label)
                    <div class="rounded-xl border border-[var(--kok-border)] p-4" wire:key="social-setting-{{ $platform }}">
                        <div class="flex items-center gap-3 text-sm font-semibold"><x-storefront.social-icon :name="$platform" class="h-5 w-5" /><span>{{ $label }}</span><label class="ms-auto"><span class="sr-only">حالة {{ $label }}</span><select wire:model="social.{{ $platform }}.enabled" class="kok-input"><option value="0">معطّل</option><option value="1">مفعّل</option></select></label></div>
                        <label class="kok-field mt-3"><span class="kok-label">رابط {{ $label }}</span><input type="url" wire:model="social.{{ $platform }}.url" dir="ltr" class="kok-input" placeholder="https://" autocomplete="url"></label>
                        @error('social.'.$platform.'.url')<small class="text-red-600">أدخل رابطاً آمناً يبدأ بـ https://.</small>@enderror
                    </div>
                @endforeach
            </div>
            <div class="grid gap-4 md:grid-cols-2">
                <label class="kok-field"><span class="kok-label">رقم واتساب الدولي</span><input type="tel" wire:model="socialWhatsAppPhone" dir="ltr" class="kok-input" placeholder="+963..."></label>
                <label class="kok-field"><span class="kok-label">الرسالة الافتراضية</span><input wire:model="socialWhatsAppMessage" class="kok-input" placeholder="مرحباً، أود الاستفسار عن..."></label>
                @error('socialWhatsAppPhone')<small class="text-red-600">أدخل رقم هاتف دولياً صحيحاً.</small>@enderror
            </div>
        </section>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <span wire:dirty class="text-sm font-semibold text-amber-600">توجد تغييرات غير محفوظة</span>
            <button class="kok-btn kok-btn-primary" wire:loading.attr="disabled">حفظ الإعدادات</button>
        </div>
    </form>
    <section id="notifications" class="kok-card p-5"><h2 class="font-black">🔔 الإشعارات</h2><p class="text-sm text-[var(--kok-muted)]">تظهر الإشعارات والطلبات الجديدة في شريط الإدارة. يمكن تشغيل صوت الطلبات من قائمة الطلبات الجديدة.</p></section>
    @can('settings.manage')<livewire:admin.settings.telegram />@endcan
</div>
