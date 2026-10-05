<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->isLocale('ar') ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f3ee">
    <title>{{ $title ?? ($storefrontSettings['store.name'] ?? 'KOKSHOPING') }}</title>
    <meta name="description" content="{{ $metaDescription ?? ($storefrontSettings['storefront.seo_description'] ?? '') }}">
    <meta name="robots" content="{{ $robots ?? 'index,follow' }}">
    <link rel="canonical" href="{{ $canonicalUrl ?? url()->current() }}">
    <meta property="og:title" content="{{ $title ?? ($storefrontSettings['store.name'] ?? 'KOKSHOPING') }}">
    <meta property="og:description" content="{{ $metaDescription ?? ($storefrontSettings['storefront.seo_description'] ?? '') }}">
    <meta property="og:url" content="{{ $canonicalUrl ?? url()->current() }}">
    <meta property="og:type" content="website">
    <x-theme-initializer />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="storefront-body" x-data="{ menuOpen: false, searchFocused: false, categoriesOpen: false, toastVisible: false, toastTimer: null }" x-on:cart-updated.window="toastVisible = false; clearTimeout(toastTimer); $nextTick(() => { toastVisible = true; toastTimer = setTimeout(() => toastVisible = false, 2800) })" x-on:keydown.escape.window="menuOpen = false; searchFocused = false; categoriesOpen = false">
    <a href="#store-content" class="store-skip-link">انتقل إلى المحتوى</a>

    @if(filled($storefrontSettings['storefront.announcement'] ?? null))
        <div class="store-announcement"><span>{{ $storefrontSettings['storefront.announcement'] }}</span></div>
    @endif

    <header class="store-header">
        <div class="store-shell store-header-main">
            <button type="button" class="store-icon-btn lg:hidden" x-on:click="menuOpen = true" aria-label="فتح قائمة الأقسام" aria-controls="store-mobile-menu" x-bind:aria-expanded="menuOpen">
                <x-storefront.icon name="menu" />
            </button>

            <a href="{{ route('storefront.home') }}" wire:navigate class="store-brand" aria-label="الصفحة الرئيسية">
                <span class="store-brand-mark">K</span>
                <span class="store-brand-word">{{ $storefrontSettings['store.name'] ?? 'KOKSHOPING' }}</span>
            </a>

            <form action="{{ route('storefront.search') }}" method="GET" class="store-search-wrap hidden lg:flex" role="search" x-on:focusin="searchFocused = true" x-on:click.outside="searchFocused = false">
                <x-storefront.icon name="search" class="store-search-icon" />
                <label for="desktop-store-search" class="sr-only">البحث في المتجر</label>
                <input id="desktop-store-search" name="q" value="{{ request('q') }}" class="store-search" placeholder="ابحث عن منتج، علامة أو قسم" autocomplete="off">
                <button class="store-search-submit">بحث</button>
                <div x-cloak x-show="searchFocused" x-transition:enter="transition-[opacity,transform] duration-200 ease-out" x-transition:enter-start="-translate-y-2 opacity-0" x-transition:enter-end="translate-y-0 opacity-100" x-transition:leave="transition-[opacity,transform] duration-150 ease-in" x-transition:leave-start="translate-y-0 opacity-100" x-transition:leave-end="-translate-y-1 opacity-0" class="store-search-discovery">
                    <div><strong>أقسام مقترحة</strong><span>اكتب للبحث في كامل المتجر</span></div>
                    <nav aria-label="اقتراحات البحث">
                        @foreach($navigationCategories->take(6) as $navigationCategory)
                            <a href="{{ route('storefront.categories.show', $navigationCategory) }}" wire:navigate>{{ $navigationCategory->name }} <x-storefront.icon name="arrow" /></a>
                        @endforeach
                    </nav>
                </div>
            </form>

            <nav class="store-primary-nav" aria-label="التنقل الرئيسي">
                <a href="{{ route('storefront.offers') }}" wire:navigate>العروض</a>
                <a href="{{ route('storefront.tracking') }}" wire:navigate>تتبع الطلب</a>
            </nav>

            <div class="store-header-actions">
                <button type="button" class="store-icon-btn" x-data="{ theme: window.KokTheme.getTheme() }" x-on:kokshopping:theme-changed.window="theme = $event.detail.theme" x-on:click="window.KokTheme.setMode(theme === 'dark' ? 'light' : 'dark')" x-bind:aria-label="theme === 'dark' ? 'تفعيل الوضع الفاتح' : 'تفعيل الوضع الداكن'">
                    <span x-show="theme !== 'dark'"><x-storefront.icon name="moon" /></span>
                    <span x-cloak x-show="theme === 'dark'"><x-storefront.icon name="sun" /></span>
                </button>
                <livewire:storefront.cart-badge />
            </div>
        </div>

        <form id="mobile-search-panel" action="{{ route('storefront.search') }}" method="GET" class="store-shell store-mobile-search lg:hidden" role="search">
            <x-storefront.icon name="search" class="store-search-icon" />
            <label for="mobile-store-search" class="sr-only">البحث في المتجر</label>
            <input id="mobile-store-search" name="q" value="{{ request('q') }}" class="store-search" placeholder="ابحث في السوق…" autocomplete="off">
            <button class="store-search-submit">بحث</button>
        </form>

        <div class="store-category-bar">
            <nav class="store-shell store-category-nav" aria-label="أقسام المتجر">
                <button type="button" class="store-all-categories" x-on:click="categoriesOpen = !categoriesOpen" x-bind:aria-expanded="categoriesOpen"><x-storefront.icon name="grid" /> كل الأقسام <x-storefront.icon name="chevron-down" /></button>
                <a href="{{ route('storefront.home') }}" wire:navigate class="store-category-link">الرئيسية</a>
                @foreach($navigationCategories->take(7) as $navigationCategory)
                    <a href="{{ route('storefront.categories.show', $navigationCategory) }}" wire:navigate class="store-category-link">{{ $navigationCategory->name }}</a>
                @endforeach
                <a href="{{ route('storefront.offers') }}" wire:navigate class="store-category-link store-category-offers">العروض</a>
            </nav>
            <div x-cloak x-show="categoriesOpen" x-transition:enter="transition-[opacity,transform] duration-200 ease-out" x-transition:enter-start="-translate-y-2 opacity-0" x-transition:enter-end="translate-y-0 opacity-100" x-transition:leave="transition-[opacity,transform] duration-150 ease-in" x-transition:leave-start="translate-y-0 opacity-100" x-transition:leave-end="-translate-y-1 opacity-0" x-on:click.outside="categoriesOpen = false" class="store-categories-popover">
                <div class="store-shell store-categories-grid">
                    @foreach($navigationCategories as $navigationCategory)
                        <a href="{{ route('storefront.categories.show', $navigationCategory) }}" wire:navigate><span>{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span><strong>{{ $navigationCategory->name }}</strong><x-storefront.icon name="arrow" /></a>
                    @endforeach
                </div>
            </div>
        </div>
    </header>

    <div x-cloak x-show="menuOpen" class="store-drawer" role="dialog" aria-modal="true" aria-label="قائمة المتجر" id="store-mobile-menu">
        <div x-show="menuOpen" x-transition.opacity.duration.180ms class="store-drawer-backdrop" x-on:click="menuOpen = false"></div>
        <aside x-show="menuOpen" x-trap.noscroll="menuOpen" x-transition:enter="transition-transform duration-300 ease-out" x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0" x-transition:leave="transition-transform duration-200 ease-in" x-transition:leave-start="translate-x-0" x-transition:leave-end="translate-x-full" class="store-drawer-panel">
            <div class="store-drawer-head">
                <span class="store-brand"><span class="store-brand-mark">K</span><span class="store-brand-word">{{ $storefrontSettings['store.name'] ?? 'KOKSHOPING' }}</span></span>
                <button type="button" class="store-icon-btn" x-on:click="menuOpen = false" aria-label="إغلاق القائمة"><x-storefront.icon name="close" /></button>
            </div>
            <nav class="store-drawer-nav">
                <a href="{{ route('storefront.home') }}" wire:navigate>الرئيسية <x-storefront.icon name="chevron" /></a>
                <a href="{{ route('storefront.offers') }}" wire:navigate>العروض الحالية <x-storefront.icon name="chevron" /></a>
                <a href="{{ route('storefront.tracking') }}" wire:navigate>تتبع طلبك <x-storefront.icon name="chevron" /></a>
                <p>تسوق حسب القسم</p>
                @foreach($navigationCategories as $navigationCategory)
                    <a href="{{ route('storefront.categories.show', $navigationCategory) }}" wire:navigate>{{ $navigationCategory->name }} <x-storefront.icon name="chevron" /></a>
                @endforeach
            </nav>
        </aside>
    </div>

    <main id="store-content" class="min-h-[60vh]">
        @if(session('storefront_success'))
            <div class="store-shell pt-4" role="status"><div class="store-alert store-alert-success"><x-storefront.icon name="check" />{{ session('storefront_success') }}</div></div>
        @endif
        {{ $slot }}
    </main>

    <footer class="store-footer">
        <div class="store-shell store-footer-grid">
            <section class="store-footer-brand">
                <div class="store-brand"><span class="store-brand-mark">K</span><strong class="store-brand-word">{{ $storefrontSettings['store.name'] ?? 'KOKSHOPING' }}</strong></div>
                <p>{{ $storefrontSettings['storefront.footer_text'] ?? '' }}</p>
            </section>
            <section><h2>تسوق</h2><div class="store-footer-links">@foreach($navigationCategories->take(5) as $navigationCategory)<a href="{{ route('storefront.categories.show', $navigationCategory) }}" wire:navigate>{{ $navigationCategory->name }}</a>@endforeach</div></section>
            <section><h2>المساعدة</h2><div class="store-footer-links"><a href="{{ route('storefront.tracking') }}" wire:navigate>تتبع الطلب</a>@foreach(['delivery' => 'معلومات التوصيل', 'returns' => 'سياسة الإرجاع', 'privacy' => 'الخصوصية', 'terms' => 'الشروط'] as $pageSlug => $pageLabel)@if(filled($storefrontSettings['storefront.page.'.$pageSlug] ?? null))<a href="{{ route('storefront.pages.show', $pageSlug) }}" wire:navigate>{{ $pageLabel }}</a>@endif @endforeach</div></section>
            <section><h2>تواصل معنا</h2><div class="store-footer-links">@if(filled($storefrontSettings['storefront.contact_phone'] ?? null))<a href="tel:{{ $storefrontSettings['storefront.contact_phone'] }}" dir="ltr">{{ $storefrontSettings['storefront.contact_phone'] }}</a>@endif @if(filled($storefrontSettings['storefront.contact_address'] ?? null))<p>{{ $storefrontSettings['storefront.contact_address'] }}</p>@endif @if(auth()->check())<a href="{{ route('admin.dashboard') }}">لوحة الإدارة</a>@else<a href="{{ route('login') }}">دخول الإدارة</a>@endif</div></section>
        </div>
        <div class="store-shell store-footer-bottom"><span>© {{ now()->year }} {{ $storefrontSettings['store.name'] ?? 'KOKSHOPING' }}</span><span>تجربة تسوق واضحة من الاختيار حتى الاستلام</span></div>
    </footer>
    <div x-cloak x-show="toastVisible" x-transition:enter="transition-[opacity,transform] duration-300 ease-out" x-transition:enter-start="translate-y-3 opacity-0" x-transition:enter-end="translate-y-0 opacity-100" x-transition:leave="transition-[opacity,transform] duration-200 ease-in" x-transition:leave-start="translate-y-0 opacity-100" x-transition:leave-end="translate-y-2 opacity-0" class="store-toast" role="status" aria-live="polite">
        <span><x-storefront.icon name="check" /></span>
        <div><strong>تمت الإضافة إلى السلة</strong><small>يمكنك متابعة التسوق أو مراجعة السلة.</small></div>
    </div>
    @livewireScripts
</body>
</html>
