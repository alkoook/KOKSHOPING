<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->isLocale('ar') ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? ($storefrontSettings['store.name'] ?? 'KOKSHOPING') }}</title>
    <meta name="description" content="{{ $metaDescription ?? ($storefrontSettings['storefront.seo_description'] ?? '') }}">
    <meta name="robots" content="{{ $robots ?? 'index,follow' }}">
    <link rel="canonical" href="{{ $canonicalUrl ?? url()->current() }}">
    <meta property="og:title" content="{{ $title ?? ($storefrontSettings['store.name'] ?? 'KOKSHOPING') }}">
    <meta property="og:description" content="{{ $metaDescription ?? ($storefrontSettings['storefront.seo_description'] ?? '') }}">
    <meta property="og:url" content="{{ $canonicalUrl ?? url()->current() }}">
    <meta property="og:type" content="website">
    <script>(()=>{const theme=localStorage.getItem('kok-store-theme')||'system';document.documentElement.classList.toggle('dark',theme==='dark'||(theme==='system'&&matchMedia('(prefers-color-scheme: dark)').matches));})();</script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="storefront-body" x-data="{ menuOpen: false, searchOpen: false }" x-on:keydown.escape.window="menuOpen = false; searchOpen = false">
    <a href="#store-content" class="sr-only focus:not-sr-only focus:fixed focus:start-4 focus:top-4 focus:z-[80] focus:rounded-lg focus:bg-[var(--kok-accent)] focus:px-4 focus:py-2 focus:text-black">انتقل إلى المحتوى</a>

    @if(filled($storefrontSettings['storefront.announcement'] ?? null))
        <div class="bg-[#17130c] px-4 py-2 text-center text-xs font-bold text-[#f3d983]">{{ $storefrontSettings['storefront.announcement'] }}</div>
    @endif

    <header class="sticky top-0 z-40 border-b bg-[color-mix(in_srgb,var(--kok-bg)_92%,transparent)] backdrop-blur-xl">
        <div class="store-shell flex h-16 items-center gap-3 lg:h-20">
            <button type="button" class="store-icon-btn lg:hidden" x-on:click="menuOpen = true" aria-label="فتح قائمة الأقسام">☰</button>
            <a href="{{ route('storefront.home') }}" wire:navigate class="flex shrink-0 items-center gap-2.5" aria-label="الصفحة الرئيسية">
                <span class="grid size-10 place-items-center rounded-xl bg-[var(--kok-accent)] font-black text-[#17130c]">K</span>
                <span class="hidden font-black tracking-[.13em] sm:block">{{ $storefrontSettings['store.name'] ?? 'KOKSHOPING' }}</span>
            </a>
            <form action="{{ route('storefront.search') }}" method="GET" class="relative hidden min-w-0 flex-1 lg:block">
                <label for="desktop-store-search" class="sr-only">البحث في المتجر</label>
                <input id="desktop-store-search" name="q" value="{{ request('q') }}" class="store-search" placeholder="ابحث عن منتج، علامة، فئة أو مواصفة…" autocomplete="off">
                <button class="absolute inset-y-1.5 end-1.5 rounded-xl bg-[var(--kok-accent)] px-5 text-sm font-black text-[#17130c]">بحث</button>
            </form>
            <nav class="hidden items-center gap-1 xl:flex" aria-label="التنقل الرئيسي">
                <a href="{{ route('storefront.home') }}" wire:navigate class="store-nav-link">الرئيسية</a>
                <a href="{{ route('storefront.offers') }}" wire:navigate class="store-nav-link">العروض</a>
                <a href="{{ route('storefront.tracking') }}" wire:navigate class="store-nav-link">تتبع الطلب</a>
            </nav>
            <div class="ms-auto flex items-center gap-1.5">
                <button type="button" class="store-icon-btn lg:hidden" x-on:click="searchOpen = !searchOpen" aria-label="فتح البحث">⌕</button>
                <button type="button" class="store-icon-btn" x-data="{ dark: document.documentElement.classList.contains('dark') }" x-on:click="dark = !dark; document.documentElement.classList.toggle('dark', dark); localStorage.setItem('kok-store-theme', dark ? 'dark' : 'light')" x-bind:aria-label="dark ? 'تفعيل الوضع الفاتح' : 'تفعيل الوضع الداكن'"><span x-text="dark ? '☀' : '◐'"></span></button>
                <livewire:storefront.cart-badge />
            </div>
        </div>
        <form x-cloak x-show="searchOpen" x-transition action="{{ route('storefront.search') }}" method="GET" class="store-shell pb-3 lg:hidden">
            <label for="mobile-store-search" class="sr-only">البحث في المتجر</label>
            <input id="mobile-store-search" name="q" value="{{ request('q') }}" class="store-search" placeholder="ماذا تبحث عنه؟">
        </form>
        <div class="hidden border-t lg:block"><nav class="store-shell flex h-11 items-center gap-1 overflow-x-auto" aria-label="الأقسام">@foreach($navigationCategories as $navigationCategory)<a href="{{ route('storefront.categories.show', $navigationCategory) }}" wire:navigate class="store-category-link">{{ $navigationCategory->name }}</a>@endforeach</nav></div>
    </header>

    <div x-cloak x-show="menuOpen" class="fixed inset-0 z-50 lg:hidden" role="dialog" aria-modal="true" aria-label="قائمة المتجر">
        <div x-show="menuOpen" x-transition.opacity class="absolute inset-0 bg-black/55" x-on:click="menuOpen = false"></div>
        <aside x-show="menuOpen" x-transition:enter="transition duration-200" x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0" class="absolute inset-y-0 start-0 w-[min(88vw,22rem)] overflow-y-auto border-e bg-[var(--kok-surface)] p-5 shadow-2xl">
            <div class="flex items-center justify-between border-b pb-4"><strong>{{ $storefrontSettings['store.name'] ?? 'KOKSHOPING' }}</strong><button type="button" class="store-icon-btn" x-on:click="menuOpen = false" aria-label="إغلاق القائمة">×</button></div>
            <nav class="grid gap-1 py-5">
                <a href="{{ route('storefront.home') }}" wire:navigate class="store-drawer-link">الرئيسية</a>
                <a href="{{ route('storefront.offers') }}" wire:navigate class="store-drawer-link">العروض الحالية</a>
                <a href="{{ route('storefront.tracking') }}" wire:navigate class="store-drawer-link">تتبع طلبك</a>
                <p class="px-3 pb-1 pt-5 text-xs font-black text-[var(--kok-muted)]">الأقسام</p>
                @foreach($navigationCategories as $navigationCategory)<a href="{{ route('storefront.categories.show', $navigationCategory) }}" wire:navigate class="store-drawer-link">{{ $navigationCategory->name }}</a>@endforeach
            </nav>
        </aside>
    </div>

    <main id="store-content" class="min-h-[60vh] pb-24 lg:pb-0">
        @if(session('storefront_success'))<div class="store-shell pt-4"><div class="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm font-bold text-emerald-700 dark:text-emerald-300">{{ session('storefront_success') }}</div></div>@endif
        {{ $slot }}
    </main>

    <footer class="mt-16 border-t bg-[var(--kok-surface)]">
        <div class="store-shell grid gap-10 py-12 sm:grid-cols-2 lg:grid-cols-4">
            <section><div class="flex items-center gap-3"><span class="grid size-10 place-items-center rounded-xl bg-[var(--kok-accent)] font-black text-black">K</span><strong>{{ $storefrontSettings['store.name'] ?? 'KOKSHOPING' }}</strong></div><p class="pt-4 text-sm leading-7 text-[var(--kok-muted)]">{{ $storefrontSettings['storefront.footer_text'] ?? '' }}</p></section>
            <section><h2 class="font-black">تسوق حسب القسم</h2><div class="grid gap-2 pt-4 text-sm text-[var(--kok-muted)]">@foreach($navigationCategories->take(5) as $navigationCategory)<a href="{{ route('storefront.categories.show', $navigationCategory) }}" wire:navigate class="hover:text-[var(--kok-accent-strong)]">{{ $navigationCategory->name }}</a>@endforeach</div></section>
            <section><h2 class="font-black">خدمة العملاء</h2><div class="grid gap-2 pt-4 text-sm text-[var(--kok-muted)]"><a href="{{ route('storefront.tracking') }}" wire:navigate>تتبع الطلب</a>@foreach(['delivery' => 'معلومات التوصيل', 'returns' => 'سياسة الإرجاع', 'privacy' => 'الخصوصية', 'terms' => 'الشروط'] as $pageSlug => $pageLabel)@if(filled($storefrontSettings['storefront.page.'.$pageSlug] ?? null))<a href="{{ route('storefront.pages.show', $pageSlug) }}" wire:navigate>{{ $pageLabel }}</a>@endif @endforeach</div></section>
            <section><h2 class="font-black">تواصل معنا</h2><div class="grid gap-2 pt-4 text-sm text-[var(--kok-muted)]">@if(filled($storefrontSettings['storefront.contact_phone'] ?? null))<a href="tel:{{ $storefrontSettings['storefront.contact_phone'] }}" dir="ltr">{{ $storefrontSettings['storefront.contact_phone'] }}</a>@endif @if(filled($storefrontSettings['storefront.contact_address'] ?? null))<p>{{ $storefrontSettings['storefront.contact_address'] }}</p>@endif @if(auth()->check())<a href="{{ route('admin.dashboard') }}">لوحة الإدارة</a>@else<a href="{{ route('login') }}">دخول الإدارة</a>@endif</div></section>
        </div>
        <div class="border-t py-4 text-center text-xs text-[var(--kok-muted)]">© {{ now()->year }} {{ $storefrontSettings['store.name'] ?? 'KOKSHOPING' }}</div>
    </footer>

    <nav class="fixed inset-x-3 bottom-3 z-40 grid grid-cols-4 rounded-2xl border bg-[color-mix(in_srgb,var(--kok-surface)_94%,transparent)] p-1.5 shadow-2xl backdrop-blur lg:hidden" aria-label="التنقل السريع">
        <a href="{{ route('storefront.home') }}" wire:navigate class="store-bottom-link"><span>⌂</span><small>الرئيسية</small></a>
        <a href="{{ route('storefront.offers') }}" wire:navigate class="store-bottom-link"><span>٪</span><small>العروض</small></a>
        <a href="{{ route('storefront.cart') }}" wire:navigate class="store-bottom-link"><span>⌑</span><small>السلة</small></a>
        <a href="{{ route('storefront.tracking') }}" wire:navigate class="store-bottom-link"><span>◎</span><small>طلبك</small></a>
    </nav>
    @livewireScripts
</body>
</html>
