<div class="space-y-6" dir="rtl">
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
                        <select wire:model="accountSelections.{{ $mapping['purpose'] }}" class="block w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-slate-900 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 dark:border-slate-600 dark:bg-slate-800 dark:text-white">
                            <option value="">{{ $mapping['account'] ? 'الحساب الحالي: '.$mapping['account']->code.' — '.$mapping['account']->name : 'اختر حساباً موجوداً' }}</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}">{{ $account->code }} — {{ $account->name }} ({{ $account->type->value }}/{{ $account->normal_balance->value }}){{ ! $account->is_active ? ' — غير نشط' : '' }}{{ ! $account->allows_posting ? ' — رقابي/غير مباشر' : '' }}{{ $account->children->isNotEmpty() ? ' — حساب أب' : '' }}</option>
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
                    <span class="font-medium text-slate-800 dark:text-slate-100">{{ $event->event }} <span class="font-normal text-slate-500">— {{ $event->actor?->name ?? 'مستخدم محذوف' }}</span></span>
                    <time class="text-xs text-slate-500" datetime="{{ $event->created_at?->toIso8601String() }}">{{ $event->created_at?->format('Y-m-d H:i') }}</time>
                    <span class="text-xs text-slate-500 dark:text-slate-400">{{ json_encode(['قبل' => $event->old_values, 'بعد' => $event->new_values], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</span>
                </div>
            @empty
                <p class="py-4 text-sm text-slate-500">لا توجد تغييرات مسجلة بعد.</p>
            @endforelse
        </div>
    </section>
</div>
