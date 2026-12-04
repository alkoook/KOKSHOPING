@php
    $loginBrandSettings = app(\App\Services\StorefrontSettings::class);
    $loginBrandName = $loginBrandSettings->get('brand.name.ar') ?: $loginBrandSettings->get('store.name', config('app.name'));
    $loginBrandMark = $loginBrandSettings->get('brand.icon_url') ?: $loginBrandSettings->get('brand.primary_logo_url');
@endphp
<div class="grid w-full max-w-5xl overflow-hidden rounded-3xl border bg-[var(--kok-surface)] shadow-2xl lg:grid-cols-[1.05fr_.95fr]">
    <section class="hidden min-h-[38rem] flex-col justify-between bg-[#0f0f10] p-10 text-white lg:flex">
        <div class="flex items-center gap-3">
            <span class="login-brand-mark grid size-11 place-items-center rounded-2xl text-lg font-black">@if($loginBrandMark)<img src="{{ $loginBrandMark }}" alt="" class="size-full object-contain">@else{{ mb_strtoupper(mb_substr($loginBrandName, 0, 1)) }}@endif</span>
            <span class="font-black">{{ $loginBrandName }}</span>
        </div>
        <div class="space-y-5">
            <p class="text-xs font-bold text-[#E5BD65]">إدارة الأعمال بثقة</p>
            <h1 class="max-w-lg text-4xl font-black leading-tight">مركز واحد لإدارة تجارة تنمو بثقة.</h1>
            <p class="max-w-md text-sm leading-7 text-zinc-400">كتالوج مرن، مخزون قابل للتتبع، وفواتير تحفظ تاريخها المالي بدقة.</p>
        </div>
        <p class="text-xs text-zinc-400">لوحة إدارة آمنة وموثوقة</p>
    </section>

    <section class="flex min-h-[38rem] items-center px-6 py-10 sm:px-12">
        <form wire:submit="login" class="w-full space-y-7">
            <div class="space-y-2">
                <div class="flex items-center gap-3 lg:hidden"><span class="login-brand-mark grid size-10 place-items-center rounded-xl font-black">@if($loginBrandMark)<img src="{{ $loginBrandMark }}" alt="" class="size-full object-contain">@else{{ mb_strtoupper(mb_substr($loginBrandName, 0, 1)) }}@endif</span><span class="font-black">{{ $loginBrandName }}</span></div>
                <p class="text-xs font-bold text-[var(--kok-accent-strong)]">مرحبًا بعودتك</p>
                <h2 class="text-3xl font-black">تسجيل الدخول</h2>
                <p class="text-sm text-[var(--kok-muted)]">استخدم حساب الإدارة المصرح لك به.</p>
            </div>

            <div class="space-y-4">
                <label class="kok-field">
                    <span class="kok-label">البريد الإلكتروني</span>
                    <input type="email" wire:model="email" autocomplete="username" class="kok-input" required autofocus>
                    @error('email')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                </label>
                <label class="kok-field">
                    <span class="kok-label">كلمة المرور</span>
                    <input type="password" wire:model="password" autocomplete="current-password" class="kok-input" required>
                    @error('password')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                </label>
                <label class="flex items-center gap-2 text-sm text-[var(--kok-muted)]">
                    <input type="checkbox" wire:model="remember" class="size-4 accent-gold-500"> تذكرني على هذا الجهاز
                </label>
            </div>

            <button type="submit" class="kok-btn kok-btn-primary w-full" wire:loading.attr="disabled">
                <span wire:loading.remove>دخول آمن</span><span wire:loading>جارٍ التحقق…</span>
            </button>
        </form>
    </section>
</div>
