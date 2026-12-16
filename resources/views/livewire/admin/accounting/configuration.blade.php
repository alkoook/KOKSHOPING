<div class="accounting-config space-y-6" dir="rtl">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900 sm:p-7">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <h1 class="text-xl font-bold text-slate-900 dark:text-white">إعداد المحاسبة</h1>
                <p class="mt-1 text-sm text-slate-600 dark:text-slate-300">إعداد العملة الوظيفية وربط أغراض الترحيل بحسابات دليل الحسابات الموجودة.</p>
            </div>
            <span class="rounded-full px-3 py-1 text-xs font-semibold {{ $configuration?->activated_at ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300' }}">
                {{ $configuration?->activated_at ? 'المحاسبة مفعلة' : 'غير مفعلة' }}
            </span>
        </div>

        <div class="mt-6 grid gap-4 md:grid-cols-[minmax(0,1fr)_auto_auto] md:items-end">
            <label class="block text-sm font-medium text-slate-700 dark:text-slate-200">
                العملة الوظيفية
                <select wire:model="functionalCurrencyCode" @disabled($configuration?->activated_at) class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-slate-900 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 disabled:opacity-60 dark:border-slate-600 dark:bg-slate-800 dark:text-white">
                    <option value="">اختر العملة</option>
                    @foreach ($currencies as $currency)
                        <option value="{{ $currency->code }}">{{ $currency->code }} — {{ $currency->name }}</option>
                    @endforeach
                </select>
                @error('functionalCurrencyCode') <span class="mt-1 block text-xs text-rose-600">{{ $message }}</span> @enderror
            </label>
            @can('accounting.configuration.manage')
                <button type="button" wire:click="saveFunctionalCurrency" @disabled($configuration?->activated_at) class="rounded-xl bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50">حفظ العملة</button>
                @if (! $configuration?->activated_at)
                    <button type="button" wire:click="activateAccounting" class="rounded-xl border border-emerald-600 px-4 py-2.5 text-sm font-semibold text-emerald-700 hover:bg-emerald-50 focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2 dark:text-emerald-300 dark:hover:bg-emerald-950">تفعيل المحاسبة صراحةً</button>
                @endif
            @endcan
        </div>
        <p class="mt-3 text-xs text-slate-500 dark:text-slate-400">يظل USD اقتراحاً إعدادياً فقط إلى أن يختاره مسؤول مخول ويحفظه. الحفظ لا يفعّل المحاسبة، وبعد التفعيل لا يمكن تغيير العملة الوظيفية.</p>
    </section>

    <section class="kok-card space-y-3 p-5" aria-labelledby="merchant-accounting-setup">
        <h2 id="merchant-accounting-setup" class="font-black">ابدأ بخطوات بسيطة</h2>
        <ol class="list-inside list-decimal space-y-1 text-sm text-[var(--kok-muted)]">
            <li>جهّز الحسابات القياسية الناقصة؛ لن يضيف النظام أي رصيد أو سعر صرف.</li>
            <li>اختر العملة الوظيفية وافتح فترة مالية تغطي تاريخ العمل، ثم فعّل المحاسبة صراحةً.</li>
            <li>يمكنك البدء برأس مال صفري وشراء المخزون على حساب المورد. الإيداعات اللاحقة تُسجّل من الخزينة بحساب مقابل واضح.</li>
        </ol>
        @can('accounting.configuration.manage')
            <button type="button" wire:click="provisionStandardAccounts" data-kok-confirm="إنشاء الحسابات القياسية الناقصة وربطها دون أرصدة أو قيود؟" wire:loading.attr="disabled" class="kok-btn kok-btn-primary">تجهيز الحسابات القياسية</button>
        @endcan
        @error('standardSetup')<p role="alert" class="text-sm text-red-700 dark:text-red-300">{{ $message }}</p>@enderror
    </section>

    <div class="grid gap-6 xl:grid-cols-2">
        @can('accounting.accounts.manage')
            <form wire:submit="createAccount" class="kok-card grid gap-4 p-5 sm:grid-cols-2">
                <div class="sm:col-span-2"><h2 class="font-black">إضافة حساب إلى الدليل</h2><p class="text-xs text-[var(--kok-muted)]">إنشاء الحساب لا يربطه تلقائياً ولا ينشئ رصيداً افتتاحياً.</p></div>
                <label class="kok-field"><span class="kok-label">رمز الحساب</span><input wire:model="newAccountCode" class="kok-input" maxlength="40" dir="ltr" required>@error('newAccountCode')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                <label class="kok-field"><span class="kok-label">اسم الحساب</span><input wire:model="newAccountName" class="kok-input" required>@error('newAccountName')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                <label class="kok-field"><span class="kok-label">التصنيف</span><select wire:model="newAccountType" class="kok-input"><option value="asset">أصل</option><option value="liability">التزام</option><option value="equity">حقوق ملكية</option><option value="revenue">إيراد</option><option value="expense">مصروف</option></select></label>
                <label class="kok-field"><span class="kok-label">الرصيد الطبيعي</span><select wire:model="newAccountBalance" class="kok-input"><option value="debit">مدين</option><option value="credit">دائن</option></select></label>
                <label class="flex items-center gap-2 text-sm sm:col-span-2"><input type="checkbox" wire:model="newAccountControl" class="rounded"> حساب رقابي محمي من الترحيل اليدوي</label>
                <button class="kok-btn kok-btn-primary sm:col-span-2" wire:loading.attr="disabled">إنشاء الحساب</button>
            </form>
        @endcan
        <section class="kok-card space-y-4 p-5">
            <div><h2 class="font-black">الفترات المالية</h2><p class="text-xs text-[var(--kok-muted)]">حدد التواريخ صراحةً؛ لا يُسمح بتداخل الفترات أو الترحيل إلى فترة مغلقة.</p></div>
            @can('accounting.periods.manage')
                <form wire:submit="createPeriod" class="grid gap-3 sm:grid-cols-2">
                    <label class="kok-field sm:col-span-2"><span class="kok-label">اسم الفترة</span><input wire:model="periodName" class="kok-input" required>@error('periodName')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    <label class="kok-field"><span class="kok-label">تبدأ في</span><input type="date" wire:model="periodStartsOn" class="kok-input" required>@error('periodStartsOn')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    <label class="kok-field"><span class="kok-label">تنتهي في</span><input type="date" wire:model="periodEndsOn" class="kok-input" required>@error('periodEndsOn')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    <button class="kok-btn kok-btn-primary sm:col-span-2" wire:loading.attr="disabled">إنشاء الفترة</button>
                </form>
            @endcan
            @error('periodStatus')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
            @can('accounting.periods.override')
                <form wire:submit="revaluePeriod" class="grid gap-3 rounded-xl border border-[var(--kok-border)] p-3 sm:grid-cols-[1fr_auto] sm:items-end">
                    <label class="kok-field"><span class="kok-label">إعادة تقييم الأرصدة النقدية بنهاية الفترة</span><select wire:model="periodRevalueId" class="kok-input" required><option value="">اختر فترة مغلقة مبدئياً</option>@foreach($periods->where('status', \App\Enums\FinancialPeriodStatus::SoftClosed) as $softClosedPeriod)<option value="{{ $softClosedPeriod->id }}">{{ $softClosedPeriod->name }} — {{ $softClosedPeriod->ends_on->format('Y-m-d') }}</option>@endforeach</select>@error('periodRevalueId')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    <button class="kok-btn kok-btn-secondary" wire:loading.attr="disabled">إعادة التقييم</button>
                    <p class="text-xs text-[var(--kok-muted)] sm:col-span-2">يشمل الخزائن المملوكة للمنصة وذمم العملاء والموردين المفتوحة. تُمنع الفترات ذات مقدمات أو حقوق رد أو أموال للغير بعملة أجنبية غير مسوّاة.</p>
                </form>
            @endcan
            @can('accounting.periods.reopen')
                <form wire:submit="reopenPeriod" class="grid gap-3 rounded-xl border border-[var(--kok-border)] p-3 sm:grid-cols-2">
                    <label class="kok-field"><span class="kok-label">فترة مغلقة لإعادة الفتح</span><select wire:model="periodReopenId" class="kok-input" required><option value="">اختر الفترة</option>@foreach($periods->where('status', \App\Enums\FinancialPeriodStatus::Closed) as $closedPeriod)<option value="{{ $closedPeriod->id }}">{{ $closedPeriod->name }}</option>@endforeach</select>@error('periodReopenId')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    <label class="kok-field"><span class="kok-label">سبب إعادة الفتح الموثق</span><input wire:model="periodReopenReason" class="kok-input" minlength="10" maxlength="500" required>@error('periodReopenReason')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    <button class="kok-btn kok-btn-danger sm:col-span-2" data-kok-confirm="هل تؤكد إعادة فتح الفترة المغلقة؟ سيُسجّل السبب في سجل التدقيق." wire:loading.attr="disabled">إعادة فتح الفترة</button>
                </form>
            @endcan
            <div class="space-y-2">@forelse($periods as $period)<div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[var(--kok-border)] p-3 text-sm"><div><strong>{{ $period->name }}</strong><p class="text-xs text-[var(--kok-muted)]" dir="ltr">{{ $period->starts_on->format('Y-m-d') }} — {{ $period->ends_on->format('Y-m-d') }}</p></div><div class="flex items-center gap-2"><span class="kok-badge">{{ match($period->status) { \App\Enums\FinancialPeriodStatus::Open => 'مفتوحة', \App\Enums\FinancialPeriodStatus::SoftClosed => 'إغلاق مبدئي', \App\Enums\FinancialPeriodStatus::Closed => 'مغلقة' } }}</span>@can('accounting.periods.manage')@if($period->status === \App\Enums\FinancialPeriodStatus::Open)<button type="button" class="kok-btn kok-btn-secondary" wire:click="changePeriodStatus({{ $period->id }}, 'soft_closed')" data-kok-confirm="تأكيد الإغلاق المبدئي للفترة؟">إغلاق مبدئي</button>@elseif($period->status === \App\Enums\FinancialPeriodStatus::SoftClosed)<button type="button" class="kok-btn kok-btn-secondary" wire:click="changePeriodStatus({{ $period->id }}, 'open')" data-kok-confirm="إعادة فتح الفترة؟">إعادة فتح</button><button type="button" class="kok-btn kok-btn-danger" wire:click="changePeriodStatus({{ $period->id }}, 'closed')" data-kok-confirm="تأكيد الإغلاق النهائي؟ تتطلب إعادة الفتح لاحقاً صلاحية مستقلة وسبباً موثقاً.">إغلاق نهائي</button>@endif@endcan</div></div>@empty<p class="text-sm text-[var(--kok-muted)]">لا توجد فترة مالية. أنشئ فترة قبل أي ترحيل.</p>@endforelse</div>
        </section>
    </div>

    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-700 dark:bg-slate-900">
        <div class="border-b border-slate-200 p-5 dark:border-slate-700">
            <h2 class="font-bold text-slate-900 dark:text-white">خريطة الحسابات</h2>
            <p class="mt-1 text-sm text-slate-600 dark:text-slate-300">لا تُنشأ حسابات أو أرصدة تلقائياً. الحسابات الضريبية اختيارية إلى حين اعتماد المعالجة النظامية.</p>
        </div>
        <div class="divide-y divide-slate-100 dark:divide-slate-800">
            @foreach ($mappings as $mapping)
                <div wire:key="mapping-{{ $mapping['purpose'] }}" class="grid gap-4 p-4 sm:grid-cols-[minmax(10rem,1fr)_minmax(14rem,2fr)_auto] sm:items-center sm:p-5">
                    <div>
                        <div class="font-semibold text-slate-900 dark:text-white">{{ $mapping['label'] }}</div>
                        <div class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ $mapping['account_type'] }} · {{ $mapping['normal_balance'] }} · {{ $mapping['required'] ? 'مطلوب عند استخدام العملية' : 'اختياري' }}</div>
                    </div>
                    <label class="block text-sm text-slate-700 dark:text-slate-200">
                        <span class="sr-only">حساب {{ $mapping['label'] }}</span>
                        <select wire:model.live="accountSelections.{{ $mapping['purpose'] }}" class="block w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-slate-900 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 dark:border-slate-600 dark:bg-slate-800 dark:text-white">
                            <option value="">{{ $mapping['account'] ? 'الحساب الحالي: '.$mapping['account']->code.' — '.$mapping['account']->name : 'اختر حساباً موجوداً' }}</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}">{{ $account->code }} — {{ $account->name }} ({{ trans('enums.AccountType.'.$account->type->value, [], 'ar') }}/{{ trans('enums.NormalBalance.'.$account->normal_balance->value, [], 'ar') }}){{ ! $account->is_active ? ' — غير نشط' : '' }}{{ ! $account->allows_posting ? ' — رقابي/غير مباشر' : '' }}{{ $account->children->isNotEmpty() ? ' — حساب أب' : '' }}</option>
                            @endforeach
                        </select>
                        @error('accountSelections.'.$mapping['purpose']) <span class="mt-1 block text-xs text-rose-600">{{ $message }}</span> @enderror
                    </label>
                    <div class="flex items-center gap-3 sm:justify-end">
                        <span class="text-xs font-medium {{ $mapping['status'] === 'valid' ? 'text-emerald-700 dark:text-emerald-300' : ($mapping['status'] === 'invalid' ? 'text-rose-700 dark:text-rose-300' : 'text-amber-700 dark:text-amber-300') }}">{{ $mapping['status'] === 'valid' ? 'صالح' : ($mapping['status'] === 'invalid' ? 'غير صالح' : 'غير مربوط') }}</span>
                        @if ($mapping['kind'] === 'control')
                            @can('accounting.treasury.configure') <button type="button" wire:click="saveMapping('{{ $mapping['purpose'] }}')" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700 hover:border-indigo-500 hover:text-indigo-700 focus:outline-none focus:ring-2 focus:ring-indigo-500/30 dark:border-slate-600 dark:text-slate-200">حفظ الربط</button> @endcan
                        @else
                            @can('accounting.accounts.manage') <button type="button" wire:click="saveMapping('{{ $mapping['purpose'] }}')" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700 hover:border-indigo-500 hover:text-indigo-700 focus:outline-none focus:ring-2 focus:ring-indigo-500/30 dark:border-slate-600 dark:text-slate-200">حفظ الربط</button> @endcan
                        @endif
                    </div>
                    @if ($mapping['errors'] !== [])
                        <ul class="space-y-1 text-xs text-rose-700 dark:text-rose-300 sm:col-span-3">@foreach ($mapping['errors'] as $error)<li>{{ $error }}</li>@endforeach</ul>
                    @endif
                </div>
            @endforeach
        </div>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900">
        <h2 class="font-bold text-slate-900 dark:text-white">سجل تغييرات الإعداد</h2>
        <div class="mt-4 divide-y divide-slate-100 dark:divide-slate-800">
            @forelse ($history as $event)
                <div class="flex flex-col gap-1 py-3 text-sm sm:flex-row sm:items-center sm:justify-between">
                    <span class="font-medium text-slate-800 dark:text-slate-100">{{ \App\Services\UserFacingMessage::auditEvent($event->event) }} <span class="font-normal text-slate-500">— {{ $event->actor?->name ?? 'مستخدم محذوف' }}</span></span>
                    <time class="text-xs text-slate-500" datetime="{{ $event->created_at?->toIso8601String() }}">{{ $event->created_at?->format('Y-m-d H:i') }}</time>
                    <span class="text-xs text-slate-500 dark:text-slate-400">حُفظت تفاصيل التغيير في سجل التدقيق الداخلي.</span>
                </div>
            @empty
                <p class="py-4 text-sm text-slate-500">لا توجد تغييرات مسجلة بعد.</p>
            @endforelse
        </div>
    </section>
</div>
