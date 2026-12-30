@php
    $brandOgImageUrl = $storefrontSettings['brand.og_image_url'] ?? null;
    $storefrontBrandName = $brandDisplayName === 'KOKSHOPING' ? 'KOKILO — كوكيلو' : $brandDisplayName;
    $pageTitle = str_replace('KOKSHOPING', 'KOKILO', $title ?? ($storefrontSettings['storefront.seo_title'] ?? $storefrontBrandName));
    $pageDescription = filled($metaDescription ?? null)
        ? $metaDescription
        : ($storefrontSettings['storefront.seo_description'] ?? $storefrontSettings['brand.description'] ?? '');
    $metaPixelId = $storefrontSettings['storefront.meta_pixel_id'] ?? null;
    $socialLabels = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'telegram' => 'Telegram', 'whatsapp' => 'WhatsApp', 'x' => 'X', 'tiktok' => 'TikTok', 'youtube' => 'YouTube'];
    $whatsAppPhone = preg_replace('/\D+/', '', (string) ($storefrontSettings['social.whatsapp.phone'] ?? ''));
    $whatsAppMessage = (string) ($storefrontSettings['social.whatsapp.message'] ?? '');
    $socialLinks = [];
    foreach ($socialLabels as $platform => $label) {
        if (($storefrontSettings['social.'.$platform.'.enabled'] ?? '0') !== '1') {
            continue;
        }
        $url = trim((string) ($storefrontSettings['social.'.$platform.'.url'] ?? ''));
        if ($platform === 'whatsapp' && $whatsAppPhone !== '') {
            $url = 'https://wa.me/'.$whatsAppPhone.($whatsAppMessage !== '' ? '?text='.rawurlencode($whatsAppMessage) : '');
        }
        if (filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https') {
            $socialLinks[$platform] = ['label' => $label, 'url' => $url];
        }
    }
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->isLocale('ar') ? 'rtl' : 'ltr' }}"@if(config('kokshoping.installation') === 'branch2') data-installation="branch2"@endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="{{ config('kokshoping.installation') === 'branch2' ? '#F5F6F9' : '#F7F4EC' }}">
    <title>{{ $pageTitle }}</title>
    <meta name="description" content="{{ $pageDescription }}">
    <meta name="robots" content="{{ $robots ?? 'index,follow' }}">
    <link rel="canonical" href="{{ $canonicalUrl ?? url()->current() }}">
    <meta property="og:title" content="{{ $pageTitle }}">
    <meta property="og:description" content="{{ $pageDescription }}">
    <meta property="og:url" content="{{ $canonicalUrl ?? url()->current() }}">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="{{ $storefrontBrandName }}">
    <meta name="twitter:card" content="{{ $brandOgImageUrl ? 'summary_large_image' : 'summary' }}">
    @if($brandOgImageUrl)<meta property="og:image" content="{{ $brandOgImageUrl }}">@endif
    <link rel="icon" href="{{ asset('images/branding/KOKILO-Brand-Assets/favicon.ico') }}" sizes="any">
    <link rel="apple-touch-icon" href="{{ asset('images/branding/KOKILO-Brand-Assets/kok-icon-192.png') }}">
    <style>
        .storefront-body {
            --kok-brand-primary: {{ $brandColors['primary'] }};
            --kok-brand-blue: {{ $brandColors['blue'] }};
            --kok-brand-navy: {{ $brandColors['navy'] }};
            --kok-brand-light: {{ $brandColors['light_indigo'] }};
            --kok-brand-white: {{ $brandColors['white'] }};
            --kok-brand-primary-dark: {{ strtoupper($brandColors['primary']) === '#4F46E5' ? '#8B8BFF' : 'color-mix(in oklab, '.$brandColors['primary'].' 42%, white)' }};
        }
        .store-social-links { display: flex; flex-wrap: wrap; gap: .7rem; margin-block-start: 1rem; }
        .store-social-links a { display: inline-grid; width: 2.7rem; height: 2.7rem; place-items: center; border: 1px solid var(--kok-border); border-radius: .7rem; color: var(--kok-text); transition: color .18s ease, background-color .18s ease; }
        .store-social-links a:hover, .store-social-links a:focus-visible { background: var(--kok-surface-2); color: var(--kok-accent); }
        .store-whatsapp-float { position: fixed; inset-inline-end: 1rem; inset-block-end: max(1rem, env(safe-area-inset-bottom)); z-index: 43; display: grid; width: 3.5rem; height: 3.5rem; place-items: center; border-radius: 50%; background: #25D366; color: #082512; box-shadow: 0 8px 22px rgba(0,0,0,.2); animation: storeWhatsAppPulse 3.6s ease-in-out infinite; }
        .store-whatsapp-float svg { width: 1.8rem; height: 1.8rem; }
        .store-whatsapp-float:focus-visible { outline: 3px solid #130926; outline-offset: 3px; }
        @keyframes storeWhatsAppPulse { 50% { box-shadow: 0 8px 22px rgba(0,0,0,.2), 0 0 0 8px rgba(37,211,102,.16); } }
        @media (max-width: 1023px) { .store-whatsapp-float { inset-block-end: calc(5.5rem + env(safe-area-inset-bottom)); } .store-whatsapp-float.is-commerce-page { inset-block-end: calc(10rem + env(safe-area-inset-bottom)); } }
        @media (prefers-reduced-motion: reduce) { .store-whatsapp-float { animation: none; } }
    </style>
    <script>
        (() => {
            const key = 'kokshopping-store-theme';
            const branchTwo = @js(config('kokshoping.installation') === 'branch2');
            const normalize = value => ({ dark: 'midnight', crimson: 'midnight', lime: 'eclipse', royal: 'eclipse', light: 'moonlight' })[value] ?? (['moonlight', 'midnight', 'eclipse'].includes(value) ? value : 'moonlight');
            const read = () => {
                try {
                    const stored = localStorage.getItem(key);
                    const theme = normalize(stored ?? localStorage.getItem('kokshopping-theme'));
                    if (stored !== theme) localStorage.setItem(key, theme);
                    return theme;
                }
                catch { return 'moonlight'; }
            };
            const apply = mode => {
                const theme = normalize(mode);
                const isDark = theme === 'midnight' || (branchTwo && theme === 'eclipse');
                document.documentElement.dataset.storeTheme = theme;
                document.documentElement.classList.toggle('dark', isDark);
                document.documentElement.style.colorScheme = isDark ? 'dark' : 'light';
                const colors = branchTwo ? { moonlight: '#F5F6F9', midnight: '#050608', eclipse: '#050608' } : { moonlight: '#F7F4EC', midnight: '#130926', eclipse: '#130926' };
                document.querySelector('meta[name="theme-color"]')?.setAttribute('content', colors[theme]);
                window.dispatchEvent(new CustomEvent('kokshopping:store-theme-changed', { detail: { mode: theme } }));
                return theme;
            };
            if (!window.KokStoreTheme) {
                window.KokStoreTheme = {
                    getMode: read,
                    setMode(mode) {
                        const theme = normalize(mode);
                        try { localStorage.setItem(key, theme); } catch {}
                        document.documentElement.classList.add('theme-transitioning');
                        apply(theme);
                        setTimeout(() => document.documentElement.classList.remove('theme-transitioning'), 220);
                    },
                };
                window.addEventListener('storage', event => { if (event.key === key) apply(read()); });
                window.addEventListener('pageshow', () => { if (document.body?.classList.contains('storefront-body')) apply(read()); });
                document.addEventListener('livewire:navigated', () => { if (document.body?.classList.contains('storefront-body')) apply(read()); });
            }
            apply(read());
        })();
    </script>
    <script>
        try { if (sessionStorage.getItem('kokilo-intro-seen')) document.documentElement.classList.add('store-intro-seen'); } catch {}
        window.addEventListener('load', () => { try { sessionStorage.setItem('kokilo-intro-seen', '1'); } catch {} }, { once: true });
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @if(config('kokshoping.installation') === 'branch2')
        @vite('resources/css/branch2-navy-champagne.css')
    @endif
    @livewireStyles
    @if(is_string($metaPixelId) && preg_match('/^\d{10,20}$/D', $metaPixelId) === 1)
        <script>
            !function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
            n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;
            n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;
            t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script',
            'https://connect.facebook.net/en_US/fbevents.js');
            fbq('init', @js($metaPixelId));
            fbq('track', 'PageView');
            window.__kokMetaPixelLastPageView = window.location.href;
        </script>
        <noscript><img height="1" width="1" style="display:none" src="https://www.facebook.com/tr?id={{ $metaPixelId }}&ev=PageView&noscript=1" alt=""></noscript>
    @endif
</head>
<body class="storefront-body" x-data="{ menuOpen: false, searchOpen: false, searchFocused: false, categoriesOpen: false, toastVisible: false, toastTimer: null, drawerSwipeStart: null, drawerDragX: 0, drawerDragging: false, init() { try { if (sessionStorage.getItem('kok-store-menu-restore-focus') === '1') { sessionStorage.removeItem('kok-store-menu-restore-focus'); this.$nextTick(() => requestAnimationFrame(() => this.$refs.menuTrigger?.focus())) } } catch {} }, openMenu() { this.menuOpen = true; this.$nextTick(() => this.$refs.drawerClose?.focus()) }, closeMenu() { this.menuOpen = false; this.drawerDragX = 0; this.$nextTick(() => this.$refs.menuTrigger?.focus()) }, navigateFromMenu() { this.menuOpen = false; try { sessionStorage.setItem('kok-store-menu-restore-focus', '1') } catch {}; document.addEventListener('livewire:navigated', () => { try { sessionStorage.removeItem('kok-store-menu-restore-focus') } catch {}; this.$nextTick(() => requestAnimationFrame(() => this.$refs.menuTrigger?.focus())) }, { once: true }) }, startDrawerSwipe(event) { this.drawerSwipeStart = { x: event.clientX, y: event.clientY, time: performance.now() }; this.drawerDragX = 0 }, moveDrawerSwipe(event) { if (! this.drawerSwipeStart) return; const dx = event.clientX - this.drawerSwipeStart.x; const dy = event.clientY - this.drawerSwipeStart.y; if (Math.abs(dy) > Math.abs(dx) && Math.abs(dy) > 10) { this.drawerSwipeStart = null; return } if (dx > 0) { this.drawerDragging = true; this.drawerDragX = dx } }, endDrawerSwipe(event) { if (! this.drawerSwipeStart) return; const dx = event.clientX - this.drawerSwipeStart.x; const elapsed = Math.max(performance.now() - this.drawerSwipeStart.time, 1); const shouldClose = dx > 80 || (dx > 0 && dx / elapsed > .45); this.drawerSwipeStart = null; this.drawerDragging = false; this.drawerDragX = 0; if (shouldClose) this.closeMenu() }, openSearch() { this.searchOpen = true; this.$nextTick(() => this.$refs.mobileSearchInput?.focus()) }, closeSearch() { this.searchOpen = false; this.$nextTick(() => this.$refs.searchTrigger?.focus()) } }" x-bind:class="{ 'store-menu-open': menuOpen, 'store-search-open': searchOpen }" x-on:resize.window="if (window.innerWidth >= 1024 && menuOpen) closeMenu()" x-on:cart-updated.window="toastVisible = false; clearTimeout(toastTimer); $nextTick(() => { toastVisible = true; toastTimer = setTimeout(() => toastVisible = false, 2800) })" x-on:keydown.escape.window="if (menuOpen) closeMenu(); if (searchOpen) closeSearch(); searchFocused = false; categoriesOpen = false">
    <div class="store-intro" aria-hidden="true"><img src="{{ asset('images/branding/KOKILO-Brand-Assets/kok-icon-512.png') }}" alt="" width="112" height="112"></div>
    <div class="store-aurora" aria-hidden="true"></div>
    <a href="#store-content" class="store-skip-link">انتقل إلى المحتوى</a>

    <header class="store-header" x-data="{ scrolled: window.scrollY > 8 }" x-on:scroll.window="scrolled = window.scrollY > 8" x-bind:class="{ 'is-scrolled': scrolled }">
        <div class="store-shell store-header-main">
            <button type="button" x-ref="menuTrigger" class="store-icon-btn lg:hidden" x-on:click="openMenu()" aria-label="فتح قائمة الأقسام" aria-controls="store-mobile-menu" x-bind:aria-expanded="menuOpen">
                <x-storefront.icon name="menu" />
            </button>

            <a href="{{ route('storefront.home') }}" wire:navigate class="store-brand" aria-label="الصفحة الرئيسية">
                <x-storefront.brand />
            </a>

            <form action="{{ route('storefront.search') }}" method="GET" class="store-search-wrap hidden lg:flex" role="search" x-on:focusin="searchFocused = true" x-on:click.outside="searchFocused = false">
                <x-storefront.icon name="search" class="store-search-icon" />
                <label for="desktop-store-search" class="sr-only">البحث في المتجر</label>
                <input id="desktop-store-search" name="q" value="{{ request('q') }}" class="store-search" placeholder="بحث" autocomplete="off">
                <button class="store-search-submit" aria-label="بحث">بحث</button>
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
                <a href="{{ route('storefront.offers') }}" wire:navigate @if(request()->routeIs('storefront.offers')) aria-current="page" @endif>العروض</a>
                <a href="{{ route('storefront.bundles') }}" wire:navigate @if(request()->routeIs('storefront.bundles*')) aria-current="page" @endif>الباقات</a>
                <a href="{{ route('storefront.feedback') }}" wire:navigate @if(request()->routeIs('storefront.feedback')) aria-current="page" @endif>آراؤكم</a>
                <a href="{{ route('storefront.tracking') }}" wire:navigate @if(request()->routeIs('storefront.tracking')) aria-current="page" @endif>تتبع الطلب</a>
            </nav>

            <div class="store-header-actions">
                <button type="button" class="store-icon-btn store-header-search lg:hidden" x-ref="searchTrigger" x-on:click="openSearch()" aria-label="البحث في المتجر" aria-controls="store-search-overlay" x-bind:aria-expanded="searchOpen"><x-storefront.icon name="search" /></button>
                <livewire:storefront.theme-toggle />
                <livewire:storefront.cart-badge />
            </div>
        </div>

        <div class="store-category-bar" x-on:click.outside="categoriesOpen = false">
            <nav class="store-shell store-category-nav" aria-label="أقسام المتجر">
                <button type="button" class="store-all-categories" x-on:click="categoriesOpen = !categoriesOpen" x-bind:aria-expanded="categoriesOpen" aria-controls="store-categories-popover"><x-storefront.icon name="grid" /> كل الأقسام <x-storefront.icon name="chevron-down" /></button>
                <a href="{{ route('storefront.home') }}" wire:navigate x-on:click="categoriesOpen = false" class="store-category-link" @if(request()->routeIs('storefront.home')) aria-current="page" @endif>الرئيسية</a>
                @foreach($navigationCategories->take(7) as $navigationCategory)
                    <a href="{{ route('storefront.categories.show', $navigationCategory) }}" wire:navigate x-on:click="categoriesOpen = false" class="store-category-link" @if(in_array($navigationCategory->id, $activeCategoryIds, true)) aria-current="{{ $navigationCategory->id === ($activeCategoryIds[0] ?? null) ? 'page' : 'location' }}" @endif>{{ $navigationCategory->name }}</a>
                @endforeach
                <a href="{{ route('storefront.offers') }}" wire:navigate x-on:click="categoriesOpen = false" class="store-category-link store-category-offers" @if(request()->routeIs('storefront.offers')) aria-current="page" @endif>العروض</a>
            </nav>
            <div x-cloak x-show="categoriesOpen" x-transition:enter="transition-transform duration-200 ease-out" x-transition:enter-start="-translate-y-2" x-transition:enter-end="translate-y-0" x-transition:leave="transition-transform duration-150 ease-in" x-transition:leave-start="translate-y-0" x-transition:leave-end="-translate-y-1" class="store-categories-popover" id="store-categories-popover" x-bind:aria-hidden="!categoriesOpen" x-bind:inert="!categoriesOpen">
                <div class="store-shell store-categories-grid">
                    @foreach($navigationCategories as $navigationCategory)
                        <a href="{{ route('storefront.categories.show', $navigationCategory) }}" wire:navigate x-on:click="categoriesOpen = false" @if(in_array($navigationCategory->id, $activeCategoryIds, true)) aria-current="{{ $navigationCategory->id === ($activeCategoryIds[0] ?? null) ? 'page' : 'location' }}" @endif><strong>{{ $navigationCategory->name }}</strong><x-storefront.icon name="arrow" /></a>
                    @endforeach
                </div>
            </div>
        </div>
    </header>

    <template x-teleport="body">
        <div x-cloak x-show="menuOpen" x-bind:aria-hidden="!menuOpen" x-bind:inert="!menuOpen" x-bind:class="{ 'is-open': menuOpen }" x-on:transitionend="if (!menuOpen && !searchOpen) document.querySelector('[aria-controls=store-mobile-menu]')?.focus()" class="store-drawer" role="dialog" aria-modal="true" aria-label="قائمة المتجر" id="store-mobile-menu">
            <div x-show="menuOpen" x-transition.opacity.duration.180ms class="store-drawer-backdrop" x-on:click="closeMenu()"></div>
            <aside x-show="menuOpen" x-trap.noscroll.noreturn="menuOpen" x-bind:style="drawerDragX ? `--drawer-drag-x: ${drawerDragX}px` : null" x-bind:class="{ 'is-dragging': drawerDragging }" x-transition:enter="transition-transform duration-[280ms] ease-out" x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0" x-transition:leave="transition-transform duration-[220ms] ease-in" x-transition:leave-start="translate-x-0" x-transition:leave-end="translate-x-full" class="store-drawer-panel">
                <div class="store-drawer-head">
                    <span class="store-brand">
                        <x-storefront.brand />
                    </span>
                    <button type="button" x-ref="drawerClose" class="store-icon-btn" x-on:click="closeMenu()" aria-label="إغلاق القائمة"><x-storefront.icon name="close" /></button>
                </div>
                <div class="store-drawer-handle" aria-hidden="true" x-on:pointerdown="startDrawerSwipe($event)" x-on:pointermove.window="moveDrawerSwipe($event)" x-on:pointerup.window="endDrawerSwipe($event)" x-on:pointercancel.window="endDrawerSwipe($event)"><span></span></div>
                <button type="button" class="store-drawer-search store-drawer-search-trigger" x-on:click="menuOpen = false; drawerDragX = 0; openSearch()" aria-controls="store-search-overlay"><x-storefront.icon name="search" /><span>ابحث عن منتج أو قسم</span><x-storefront.icon name="arrow" /></button>
                <nav class="store-drawer-nav">
                    <a @class(['is-active' => request()->routeIs('storefront.home')]) @if(request()->routeIs('storefront.home')) aria-current="page" @endif href="{{ route('storefront.home') }}" wire:navigate x-on:click="navigateFromMenu()"><x-storefront.icon name="home" /><span>الرئيسية</span><x-storefront.icon name="chevron" /></a>
                    <a @class(['is-active' => request()->routeIs('storefront.offers')]) @if(request()->routeIs('storefront.offers')) aria-current="page" @endif href="{{ route('storefront.offers') }}" wire:navigate x-on:click="navigateFromMenu()"><x-storefront.icon name="tag" /><span>العروض الحالية</span><x-storefront.icon name="chevron" /></a>
                    <a @class(['is-active' => request()->routeIs('storefront.bundles*')]) @if(request()->routeIs('storefront.bundles*')) aria-current="page" @endif href="{{ route('storefront.bundles') }}" wire:navigate x-on:click="navigateFromMenu()"><x-storefront.icon name="grid" /><span>الباقات</span><x-storefront.icon name="chevron" /></a>
                    <a @class(['is-active' => request()->routeIs('storefront.cart')]) @if(request()->routeIs('storefront.cart')) aria-current="page" @endif href="{{ route('storefront.cart') }}" wire:navigate x-on:click="navigateFromMenu()"><x-storefront.icon name="cart" /><span>سلة التسوق</span><x-storefront.icon name="chevron" /></a>
                </nav>
                <section class="store-drawer-categories" x-data="{ expanded: @js(count($activeCategoryIds) > 0) }">
                    <button type="button" class="store-drawer-accordion-trigger" x-on:click="expanded = !expanded" x-bind:aria-expanded="expanded" aria-controls="store-drawer-category-list"><span><x-storefront.icon name="grid" /> الأقسام</span><x-storefront.icon name="chevron-down" /></button>
                    <div id="store-drawer-category-list" x-show="expanded" x-transition:enter="transition-[opacity,transform] duration-180 ease-out" x-transition:enter-start="-translate-y-1 opacity-0" x-transition:enter-end="translate-y-0 opacity-100" x-transition:leave="transition-[opacity,transform] duration-150 ease-in" x-transition:leave-start="translate-y-0 opacity-100" x-transition:leave-end="-translate-y-1 opacity-0" class="store-drawer-category-list" x-bind:class="{ 'is-expanded': expanded }" x-bind:aria-hidden="!expanded" x-bind:inert="!expanded">
                        @foreach($navigationCategories as $navigationCategory)
                        <a @class(['is-active' => in_array($navigationCategory->id, $activeCategoryIds, true)]) @if(in_array($navigationCategory->id, $activeCategoryIds, true)) aria-current="{{ $navigationCategory->id === ($activeCategoryIds[0] ?? null) ? 'page' : 'location' }}" @endif href="{{ route('storefront.categories.show', $navigationCategory) }}" wire:navigate x-on:click="navigateFromMenu()">{{ $navigationCategory->name }}<x-storefront.icon name="chevron" /></a>
                        @endforeach
                    </div>
                </section>
                <a class="store-drawer-track" href="{{ route('storefront.tracking') }}" wire:navigate x-on:click="navigateFromMenu()"><x-storefront.icon name="package" /><span>تتبع طلبك</span><x-storefront.icon name="chevron" /></a>
                @if(filled($storefrontSettings['store.whatsapp'] ?? null))
                    <a class="store-drawer-contact" href="https://wa.me/{{ preg_replace('/\D+/', '', (string) $storefrontSettings['store.whatsapp']) }}" target="_blank" rel="noopener noreferrer"><x-storefront.icon name="phone" /> تواصل عبر واتساب</a>
                @endif
                <footer class="store-drawer-footer"><span>المظهر</span><livewire:storefront.theme-toggle /></footer>
            </aside>
        </div>
    </template>

    <template x-teleport="body">
    <div x-cloak x-show="searchOpen" x-on:click.self="closeSearch()" x-on:keydown.escape.window="closeSearch()" class="store-search-overlay" id="store-search-overlay" role="dialog" aria-modal="true" aria-label="بحث المتجر" x-trap.noscroll="searchOpen" x-init="$watch('searchOpen', value => { if (value) $nextTick(() => $refs.mobileSearchInput?.focus()) })">
        <div class="store-search-overlay-head"><strong>بحث المنتجات</strong><button type="button" class="store-icon-btn" x-on:click="closeSearch()" aria-label="إغلاق البحث"><x-storefront.icon name="close" /></button></div>
        <form action="{{ route('storefront.search') }}" method="GET" class="store-search-overlay-form" role="search">
            <x-storefront.icon name="search" />
            <label class="sr-only" for="store-mobile-search-input">عبارة البحث</label>
            <input id="store-mobile-search-input" x-ref="mobileSearchInput" name="q" value="{{ request('q') }}" placeholder="ابحث عن منتج أو قسم" enterkeyhint="search" autocomplete="off" spellcheck="false">
            <button type="button" class="store-search-overlay-clear" x-cloak x-on:click="$refs.mobileSearchInput.value = ''; $refs.mobileSearchInput.focus()" aria-label="مسح البحث"><x-storefront.icon name="close" /></button>
            <button type="submit" class="store-search-overlay-submit" aria-label="بحث"><x-storefront.icon name="arrow" /></button>
        </form>
        @if($navigationCategories->isNotEmpty())
            <section class="store-search-suggestions"><p>تصفح الأقسام</p><div>@foreach($navigationCategories->take(6) as $navigationCategory)<a href="{{ route('storefront.categories.show', $navigationCategory) }}" wire:navigate x-on:click="searchOpen = false">{{ $navigationCategory->name }}<x-storefront.icon name="chevron" /></a>@endforeach</div></section>
        @endif
    </div>
    </template>

    <main id="store-content" class="relative min-h-[60vh]">
        @if(session('storefront_success'))
            <div class="store-shell pt-4" role="status"><div class="store-alert store-alert-success"><x-storefront.icon name="check" />{{ session('storefront_success') }}</div></div>
        @endif
        {{ $slot }}
    </main>

    <footer class="store-footer">
        <div class="store-shell store-footer-grid">
            <section class="store-footer-brand">
                <div class="store-brand">
                    <x-storefront.brand monogram />
                    <x-storefront.brand />
                </div>
                @if(filled($storefrontSettings['brand.slogan.ar'] ?? null))<p>{{ $storefrontSettings['brand.slogan.ar'] }}</p>@endif
                <p>{{ filled($storefrontSettings['storefront.footer_text'] ?? null) ? $storefrontSettings['storefront.footer_text'] : ($storefrontSettings['brand.description'] ?? '') }}</p>
                @if($socialLinks !== [])<nav class="store-social-links" aria-label="التواصل الاجتماعي">@foreach($socialLinks as $platform => $link)<a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer" aria-label="{{ $link['label'] }}"><x-storefront.social-icon :name="$platform" /></a>@endforeach</nav>@endif
            </section>
            <section><h2>تسوق</h2><div class="store-footer-links">@foreach($navigationCategories->take(5) as $navigationCategory)<a href="{{ route('storefront.categories.show', $navigationCategory) }}" wire:navigate>{{ $navigationCategory->name }}</a>@endforeach</div></section>
            <section><h2>المساعدة</h2><div class="store-footer-links"><a href="{{ route('storefront.tracking') }}" wire:navigate>تتبع الطلب</a><a href="{{ route('storefront.feedback') }}" wire:navigate>آراؤكم واقتراحاتكم</a>@foreach(['delivery' => 'معلومات التوصيل', 'returns' => 'سياسة الإرجاع', 'privacy' => 'الخصوصية', 'terms' => 'الشروط'] as $pageSlug => $pageLabel)@if(filled($storefrontSettings['storefront.page.'.$pageSlug] ?? null))<a href="{{ route('storefront.pages.show', $pageSlug) }}" wire:navigate>{{ $pageLabel }}</a>@endif @endforeach</div></section>
            <section><h2>تواصل معنا</h2><div class="store-footer-links">
                @php($storePhone = $storefrontSettings['store.phone'] ?? $storefrontSettings['storefront.contact_phone'] ?? null)
                @php($storeAddress = $storefrontSettings['store.address'] ?? $storefrontSettings['storefront.contact_address'] ?? null)
                @if(filled($storefrontSettings['store.legal_name'] ?? null))<strong>{{ $storefrontSettings['store.legal_name'] }}</strong>@endif
                @if(filled($storePhone))<a href="tel:{{ $storePhone }}" dir="ltr">{{ $storePhone }}</a>@endif
                @if(filled($storefrontSettings['store.whatsapp'] ?? null))<a href="https://wa.me/{{ preg_replace('/\D+/', '', (string) $storefrontSettings['store.whatsapp']) }}" target="_blank" rel="noopener noreferrer" dir="ltr">واتساب: {{ $storefrontSettings['store.whatsapp'] }}</a>@endif
                @if(filled($storefrontSettings['store.email'] ?? null))<a href="mailto:{{ $storefrontSettings['store.email'] }}">{{ $storefrontSettings['store.email'] }}</a>@endif
                @if(filled($storeAddress) || filled($storefrontSettings['store.city'] ?? null) || filled($storefrontSettings['store.country'] ?? null))<p>{{ collect([$storeAddress, $storefrontSettings['store.city'] ?? null, $storefrontSettings['store.country'] ?? null])->filter()->implode('، ') }}</p>@endif
                @if(filled($storefrontSettings['store.working_hours'] ?? null))<p>{{ $storefrontSettings['store.working_hours'] }}</p>@endif
                @if(auth()->check())<a href="{{ route('admin.dashboard') }}">لوحة الإدارة</a>@else<a href="{{ route('login') }}">دخول الإدارة</a>@endif
            </div></section>
        </div>
        <div class="store-shell store-footer-bottom"><span>© {{ now()->year }} {{ $storefrontBrandName }}</span><a href="{{ route('storefront.tracking') }}" wire:navigate>تتبّع طلبك <x-storefront.icon name="arrow" /></a></div>
    </footer>
    @if(isset($socialLinks['whatsapp']))<a href="{{ $socialLinks['whatsapp']['url'] }}" target="_blank" rel="noopener noreferrer" title="تواصل معنا عبر واتساب" aria-label="تواصل معنا عبر واتساب" @class(['store-whatsapp-float', 'is-commerce-page' => request()->routeIs('storefront.products.show', 'storefront.cart', 'storefront.checkout')])><x-storefront.social-icon name="whatsapp" /></a>@endif
    @unless(request()->routeIs('storefront.checkout'))
        <nav class="store-bottom-nav" aria-label="تنقل المتجر" x-data="{ hidden: false, lastY: window.scrollY }" x-on:scroll.window="if (Math.abs(window.scrollY - lastY) > 8) { hidden = window.scrollY > lastY && window.scrollY > 120; lastY = window.scrollY }" x-bind:class="{ 'is-hidden': hidden }">
            <a @class(['is-active' => request()->routeIs('storefront.home')]) href="{{ route('storefront.home') }}" wire:navigate @if(request()->routeIs('storefront.home')) aria-current="page" @endif><x-storefront.icon name="home" /><span>الرئيسية</span></a>
            <a @class(['is-active' => request()->routeIs('storefront.categories.show')]) href="{{ $navigationCategories->isNotEmpty() ? route('storefront.categories.show', $navigationCategories->first()) : route('storefront.home').'#store-categories' }}" wire:navigate @if(request()->routeIs('storefront.categories.show')) aria-current="location" @endif><x-storefront.icon name="grid" /><span>الأقسام</span></a>
            <a @class(['is-active' => request()->routeIs('storefront.offers')]) href="{{ route('storefront.offers') }}" wire:navigate @if(request()->routeIs('storefront.offers')) aria-current="page" @endif><x-storefront.icon name="tag" /><span>العروض</span></a>
            <a @class(['is-active' => request()->routeIs('storefront.tracking')]) href="{{ route('storefront.tracking') }}" wire:navigate @if(request()->routeIs('storefront.tracking')) aria-current="page" @endif><x-storefront.icon name="package" /><span>تتبع</span></a>
        </nav>
    @endunless
    <div x-cloak x-show="toastVisible" x-transition:enter="transition-[opacity,transform] duration-300 ease-out" x-transition:enter-start="translate-y-3 opacity-0" x-transition:enter-end="translate-y-0 opacity-100" x-transition:leave="transition-[opacity,transform] duration-200 ease-in" x-transition:leave-start="translate-y-0 opacity-100" x-transition:leave-end="translate-y-2 opacity-0" class="store-toast" role="status" aria-live="polite">
        <span><x-storefront.icon name="check" /></span>
        <div><strong>تمت الإضافة إلى السلة</strong><small>يمكنك متابعة التسوق أو مراجعة السلة.</small></div>
    </div>
    <div x-data="{ message: '', timer: null }" x-on:storefront-cart-error.window="message = $event.detail.message; clearTimeout(timer); timer = setTimeout(() => message = '', 5000)" x-cloak x-show="message" class="store-toast" role="alert" aria-live="assertive"><span><x-storefront.icon name="close" /></span><strong x-text="message"></strong><button type="button" x-on:click="message = ''" aria-label="إغلاق التنبيه">×</button></div>
    <div x-data="{ open: false, close() { this.open = false } }" x-on:storefront-cart-added.window="open = true; $nextTick(() => $refs.continueShopping?.focus())" x-on:keydown.escape.window="close()">
        <div x-cloak x-show="open" x-transition.opacity.duration.180ms x-trap.noscroll="open" class="store-cart-confirmation" role="dialog" aria-modal="true" aria-labelledby="store-cart-confirmation-title" x-on:click.self="close()">
            <div class="store-cart-confirmation-panel" x-show="open" x-transition:enter="transition-[opacity,transform] duration-200 ease-out" x-transition:enter-start="translate-y-3 opacity-0" x-transition:enter-end="translate-y-0 opacity-100">
                <span class="store-cart-confirmation-icon" aria-hidden="true"><x-storefront.icon name="check" /></span>
                <h2 id="store-cart-confirmation-title">تمت إضافة المنتج إلى السلة</h2>
                <p>منتجك في السلة. يمكنك إكمال الطلب أو متابعة التسوق.</p>
                <div class="store-cart-confirmation-actions">
                    <a href="{{ route('storefront.cart') }}" wire:navigate class="store-btn store-btn-primary" x-on:click="close()">الذهاب إلى السلة</a>
                    <button type="button" class="store-btn store-btn-secondary" x-ref="continueShopping" x-on:click="close()">متابعة التسوق</button>
                </div>
            </div>
        </div>
    </div>
    @livewireScripts
</body>
</html>
