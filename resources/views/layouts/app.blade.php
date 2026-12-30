@php
    $adminBrandSettings = app(\App\Services\StorefrontSettings::class);
    $adminBrandName = app()->isLocale('ar')
        ? ($adminBrandSettings->get('brand.name.ar') ?: $adminBrandSettings->get('brand.name.en') ?: $adminBrandSettings->get('store.name', config('app.name')))
        : ($adminBrandSettings->get('brand.name.en') ?: $adminBrandSettings->get('store.name', config('app.name')));
    $adminBrandMark = $adminBrandSettings->get('brand.icon_url') ?: $adminBrandSettings->get('brand.primary_logo_url');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->isLocale('ar') ? 'rtl' : 'ltr' }}" @if(config('kokshoping.installation') === 'branch2') data-installation="branch2" @endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#F6F3EB">
    <link rel="icon" href="{{ asset('images/branding/KOKILO-Brand-Assets/favicon.ico') }}" sizes="any">
    <title>{{ $title ?? 'لوحة الإدارة' }} · {{ $adminBrandName }}</title>
    <x-theme-initializer :default-mode="auth()->user()->theme ?? 'system'" :server-mode="auth()->check()" :light-color="config('kokshoping.installation') === 'branch2' ? '#F5F6F9' : '#f3f2ef'" :dark-color="config('kokshoping.installation') === 'branch2' ? '#050608' : '#15171b'" />
    @vite(['resources/css/app.css', 'resources/css/admin-liquid-gold.css', 'resources/js/app.js'])
    @if(config('kokshoping.installation') === 'branch2')
        @vite('resources/css/branch2-navy-champagne.css')
    @endif
    @livewireStyles
</head>
<body class="admin-body" x-data="{ drawer: false, collapsed: localStorage.getItem('kok-sidebar') === 'collapsed', viewportWidth: window.innerWidth, openNavGroup: null, activeNavGroup: null, themeMode: window.KokTheme.getMode(), themeOpen: false, accountOpen: false, init() { const active = this.$el.querySelector('.admin-nav-group.is-active')?.dataset.navGroup || null; this.activeNavGroup = active; const saved = localStorage.getItem('kok-admin-open-nav-group'); const samePage = localStorage.getItem('kok-admin-open-nav-path') === location.pathname; this.openNavGroup = samePage ? (saved || null) : active; const savedTheme = @js(session('theme_mode')); if (savedTheme) { this.setTheme(savedTheme) } }, setTheme(mode) { this.themeMode = window.KokTheme.setMode(mode) }, isNavGroupOpen(name) { return this.openNavGroup === name }, toggleNavGroup(name) { this.openNavGroup = this.isNavGroupOpen(name) ? null : name; localStorage.setItem('kok-admin-open-nav-group', this.openNavGroup || ''); localStorage.setItem('kok-admin-open-nav-path', location.pathname) }, syncNavGroup() { const active = this.$el.querySelector('.admin-nav-group.is-active')?.dataset.navGroup || null; if (active !== this.activeNavGroup) { this.activeNavGroup = active; this.openNavGroup = active; localStorage.setItem('kok-admin-open-nav-group', active || ''); localStorage.setItem('kok-admin-open-nav-path', location.pathname) } }, closeDrawer() { this.drawer = false; this.$nextTick(() => requestAnimationFrame(() => this.$refs.menuTrigger?.focus())) } }" x-bind:class="{ 'admin-drawer-open': drawer }" x-on:resize.window="viewportWidth = window.innerWidth" x-on:livewire:navigated.window="syncNavGroup()" x-on:kokshopping:theme-changed.window="themeMode = $event.detail.mode" x-on:kokshopping:set-theme.window="setTheme($event.detail.mode)" x-on:keydown.escape.window="drawer && closeDrawer()">
    <div class="admin-shell" x-bind:class="{ 'is-collapsed': collapsed }" x-init="$el.classList.add('liquid-gold-entrance'); setTimeout(() => $el.classList.remove('liquid-gold-entrance'), 950)">
        <div x-cloak x-show="drawer" x-transition.opacity.duration.160ms class="admin-sidebar-backdrop" x-on:click="closeDrawer()"></div>

        <aside id="admin-sidebar" class="admin-sidebar" x-data="{ swipeStart: null, dragX: 0, dragging: false, startSwipe(event) { this.swipeStart = { x: event.clientX, y: event.clientY, time: performance.now() } }, moveSwipe(event) { if (! this.swipeStart) return; const dx = event.clientX - this.swipeStart.x; const dy = event.clientY - this.swipeStart.y; if (Math.abs(dy) > Math.abs(dx) && Math.abs(dy) > 10) { this.swipeStart = null; return } if (dx > 0) { this.dragging = true; this.dragX = dx } }, endSwipe(event) { if (! this.swipeStart) return; const dx = event.clientX - this.swipeStart.x; const elapsed = Math.max(performance.now() - this.swipeStart.time, 1); const close = dx > 80 || (dx > 0 && dx / elapsed > .45); this.swipeStart = null; this.dragging = false; this.dragX = 0; if (close) closeDrawer() } }" x-bind:class="drawer ? 'is-open' : ''" x-bind:style="dragX ? `--drawer-drag-x: ${dragX}px` : null" x-bind:aria-hidden="window.innerWidth < 1024 && !drawer" x-on:click="if (window.innerWidth < 1024 && $event.target.closest('a')) { drawer = false; sessionStorage.setItem('kok-admin-drawer-restore-focus', '1') }" x-on:livewire:navigated.window="if (sessionStorage.getItem('kok-admin-drawer-restore-focus') === '1') { sessionStorage.removeItem('kok-admin-drawer-restore-focus'); $nextTick(() => $refs.menuTrigger?.focus()) }" x-trap.noscroll="drawer" aria-label="التنقل الإداري">
            <div class="admin-sidebar-head">
                <a href="{{ route('admin.dashboard') }}" wire:navigate class="admin-brand" aria-label="{{ $adminBrandName }} Admin">
                    <span class="admin-brand-mark">@if($adminBrandMark)<img src="{{ $adminBrandMark }}" alt="" class="admin-brand-image">@else{{ mb_strtoupper(mb_substr($adminBrandName, 0, 1)) }}@endif</span>
                    <span class="admin-brand-copy"><strong>{{ $adminBrandName }}</strong><small>لوحة الإدارة</small></span>
                </a>
                <button type="button" class="admin-icon-button admin-sidebar-close lg:hidden" x-ref="drawerClose" x-on:click="closeDrawer()" aria-label="إغلاق القائمة"><x-admin.icon name="close" /></button>
                <button type="button" class="admin-icon-button admin-collapse-control hidden lg:grid" x-on:click="collapsed = !collapsed; localStorage.setItem('kok-sidebar', collapsed ? 'collapsed' : 'expanded')" x-bind:aria-label="collapsed ? 'توسيع القائمة الجانبية' : 'طي القائمة الجانبية'"><x-admin.icon name="panel" /></button>
            </div>

            <div class="admin-sidebar-handle" aria-hidden="true" x-on:pointerdown="startSwipe($event)" x-on:pointermove.window="moveSwipe($event)" x-on:pointerup.window="endSwipe($event)" x-on:pointercancel.window="endSwipe($event)"><span></span></div>

            <nav class="admin-navigation overflow-y-auto">
                <x-admin.nav-group name="overview" title="لوحة القيادة" icon="dashboard" :active="request()->routeIs('admin.dashboard')">
                    @can('dashboard.view') <x-nav-link :href="route('admin.dashboard')" :active="request()->routeIs('admin.dashboard')" icon="dashboard">لوحة القيادة</x-nav-link> @endcan
                </x-admin.nav-group>
                <x-admin.nav-group name="commerce" title="التجارة والمبيعات" icon="orders" :active="request()->routeIs('admin.orders.*', 'admin.sales.*')">
                    @can('orders.view') <x-nav-link :href="route('admin.orders.index')" :active="request()->routeIs('admin.orders.*')" icon="orders">الطلبات <span class="admin-nav-badge" x-data="{ count: {{ \App\Models\AdminNotification::query()->where('user_id', auth()->id())->where('kind', 'order')->whereNull('read_at')->count() }} }" x-on:kok:order-count.window="count = $event.detail.count" x-show="count > 0" x-text="count" aria-label="طلبات جديدة"></span></x-nav-link> @endcan
                    @can('sales.view') <x-nav-link :href="route('admin.sales.index')" :active="request()->routeIs('admin.sales.*')" icon="sales">المبيعات</x-nav-link> @endcan
                </x-admin.nav-group>
                <x-admin.nav-group name="catalog" title="المنتجات والمخزون" icon="products" :active="request()->routeIs('admin.products.*', 'admin.categories.*', 'admin.catalog.*', 'admin.promotions.*', 'admin.bundles.*', 'admin.inventory.*')">
                    @can('catalog.view') <x-nav-link :href="route('admin.products.index')" :active="request()->routeIs('admin.products.*')" icon="products">المنتجات</x-nav-link> @endcan
                    @can('categories.manage') <x-nav-link :href="route('admin.categories.index')" :active="request()->routeIs('admin.categories.*')" icon="categories">التصنيفات</x-nav-link> @endcan
                    @can('promotions.manage') <x-nav-link :href="route('admin.promotions.index')" :active="request()->routeIs('admin.promotions.*')" icon="products">العروض</x-nav-link> @endcan
                    @can('promotions.manage') <x-nav-link :href="route('admin.bundles.index')" :active="request()->routeIs('admin.bundles.*')" icon="products">الباقات</x-nav-link> @endcan
                    @canany(['brands.manage', 'attributes.manage']) <x-nav-link :href="route('admin.catalog.master-data')" :active="request()->routeIs('admin.catalog.*')" icon="catalog">بيانات الكتالوج</x-nav-link> @endcanany
                    @can('inventory.view') <x-nav-link :href="route('admin.inventory.index')" :active="request()->routeIs('admin.inventory.*')" icon="inventory">المخزون</x-nav-link> @endcan
                </x-admin.nav-group>
                <x-admin.nav-group name="supply" title="المشتريات والتوريد" icon="purchases" :active="request()->routeIs('admin.purchases.*')">
                    @can('purchases.view') <x-nav-link :href="route('admin.purchases.index')" :active="request()->routeIs('admin.purchases.*')" icon="purchases">المشتريات</x-nav-link> @endcan
                </x-admin.nav-group>
                <x-admin.nav-group name="shipping" title="الشحن والتوصيل" icon="orders" :active="request()->routeIs('admin.delivery.*', 'admin.couriers.*', 'admin.shipping.*')">
                    @can('delivery.dispatch') <x-nav-link :href="route('admin.delivery.index')" :active="request()->routeIs('admin.delivery.*')" icon="orders">عمليات التوصيل</x-nav-link> @endcan
                    @can('delivery.couriers.manage') <x-nav-link :href="route('admin.couriers.index')" :active="request()->routeIs('admin.couriers.*')" icon="users">المندوبون</x-nav-link> @endcan
                    @can('settings.manage') <x-nav-link :href="route('admin.shipping.index')" :active="request()->routeIs('admin.shipping.*')" icon="settings">طرق الشحن</x-nav-link> @endcan
                </x-admin.nav-group>
                @canany(['customers.manage', 'suppliers.manage'])
                    <x-admin.nav-group name="owed" title="إلي وعليي" icon="customers" :active="request()->routeIs('admin.customers.*', 'admin.suppliers.*')">
                        @can('customers.manage') <x-nav-link :href="route('admin.customers.debts')" :active="request()->routeIs('admin.customers.debts')" icon="customers">إلي من العملاء</x-nav-link> @endcan
                        @can('suppliers.manage') <x-nav-link :href="route('admin.suppliers.debts')" :active="request()->routeIs('admin.suppliers.debts')" icon="suppliers">عليي للموردين</x-nav-link> @endcan
                        @can('customers.manage') <x-nav-link :href="route('admin.customers.index')" :active="request()->routeIs('admin.customers.index', 'admin.customers.show')" icon="customers">دليل العملاء</x-nav-link> @endcan
                        @can('suppliers.manage') <x-nav-link :href="route('admin.suppliers.index')" :active="request()->routeIs('admin.suppliers.index', 'admin.suppliers.show')" icon="suppliers">دليل الموردين</x-nav-link> @endcan
                    </x-admin.nav-group>
                @endcanany
                @can('feedback.manage')
                    <x-admin.nav-group name="support" title="الدعم" icon="bell" :active="request()->routeIs('admin.feedback.*')">
                        <x-nav-link :href="route('admin.feedback.index')" :active="request()->routeIs('admin.feedback.index')" icon="bell">آراء الزبائن</x-nav-link>
                    </x-admin.nav-group>
                @endcan
                <x-admin.nav-group name="finance" title="المالية" icon="expenses" :active="request()->routeIs('admin.expenses.*', 'admin.accounting.treasury')">
                    @can('expenses.manage') <x-nav-link :href="route('admin.expenses.index')" :active="request()->routeIs('admin.expenses.*')" icon="expenses">المصروفات</x-nav-link> @endcan
                    @canany(['accounting.treasury.configure', 'accounting.treasury.manage']) <x-nav-link :href="route('admin.accounting.treasury')" :active="request()->routeIs('admin.accounting.treasury')" icon="expenses">خزينة المتجر</x-nav-link> @endcanany
                    @can('delivery.dispatch') @can('delivery.settle') <x-nav-link :href="route('admin.delivery.index', ['legacy' => 1]).'#courier-collections'" :active="false" icon="expenses">تسوية عهد تاريخية</x-nav-link> @endcan @endcan
                </x-admin.nav-group>
                <x-admin.nav-group name="analysis" title="التقارير والتحليلات" icon="reports" :active="request()->routeIs('admin.reports.*', 'admin.background-tasks.*')">
                    @can('reports.view') <x-nav-link :href="route('admin.reports.center')" :active="request()->routeIs('admin.reports.*')" icon="reports">التقارير والتحليلات</x-nav-link> @endcan
                    @canany(['reports.view', 'orders.view']) <x-nav-link :href="route('admin.background-tasks.index')" :active="request()->routeIs('admin.background-tasks.*')" icon="reports">ملفات التصدير</x-nav-link> @endcanany
                </x-admin.nav-group>
                <x-admin.nav-group name="system" title="إدارة النظام" icon="settings" :active="request()->routeIs('admin.users.*', 'admin.audit.*', 'admin.settings.*', 'admin.setup.*', 'admin.accounting.configuration', 'admin.accounting.exchange-rates')">
                    @if(auth()->user()?->hasRole('Super Admin')) <x-nav-link :href="route('admin.setup.readiness')" :active="request()->routeIs('admin.setup.*')" icon="settings">{{ __('setup.navigation') }}</x-nav-link> @endif
                    @canany(['accounting.accounts.manage', 'accounting.periods.manage', 'accounting.treasury.configure', 'accounting.configuration.manage']) <x-nav-link :href="route('admin.accounting.configuration')" :active="request()->routeIs('admin.accounting.configuration')" icon="reports">إعداد المحاسبة</x-nav-link> @endcanany
                    @can('accounting.exchange-rates.manage') <x-nav-link :href="route('admin.accounting.exchange-rates')" :active="request()->routeIs('admin.accounting.exchange-rates')" icon="reports">أسعار الصرف اليومية</x-nav-link> @endcan
                    @can('users.manage') <x-nav-link :href="route('admin.users.index')" :active="request()->routeIs('admin.users.*')" icon="users">المستخدمون</x-nav-link> @endcan
                    @can('audit.view') <x-nav-link :href="route('admin.audit.index')" :active="request()->routeIs('admin.audit.*')" icon="audit">سجل التدقيق</x-nav-link> @endcan
                    @can('settings.manage') <x-nav-link :href="route('admin.settings.index')" :active="request()->routeIs('admin.settings.*')" icon="settings">الإعدادات</x-nav-link> @endcan
                </x-admin.nav-group>
            </nav>

            <div class="admin-sidebar-foot">
                <a href="{{ route('storefront.home') }}" class="admin-sidebar-utility" data-tooltip="فتح المتجر"><x-admin.icon name="store" /><span class="admin-nav-label">فتح المتجر</span></a>
                <div class="admin-sidebar-status"><span class="admin-status-dot"></span><span class="admin-nav-label"><strong>النظام متصل</strong><small>كل الخدمات تعمل</small></span></div>
            </div>
        </aside>

        <div class="admin-workspace">
            <header class="admin-topbar">
                <div class="admin-topbar-inner">
                    <div class="admin-page-context">
                        <button type="button" class="admin-icon-button lg:hidden" x-ref="menuTrigger" x-on:click="drawer = true; $nextTick(() => $refs.drawerClose?.focus())" aria-label="فتح القائمة" aria-controls="admin-sidebar" x-bind:aria-expanded="drawer"><x-admin.icon name="menu" /></button>
                        <div class="admin-page-context-copy"><span>{{ $adminBrandName }} / الإدارة</span><strong>{{ $title ?? 'لوحة الإدارة' }}</strong></div>
                    </div>

                    <livewire:admin.global-search />

                    <div class="admin-topbar-actions">
                        <livewire:admin.notification-indicators />
                        <div class="admin-theme-switch" role="group" aria-label="اختيار المظهر">
                            <button type="button" x-on:click="setTheme('light')" x-bind:class="themeMode === 'light' ? 'is-selected' : ''" x-bind:aria-pressed="themeMode === 'light'" aria-label="المظهر الفاتح"><x-admin.icon name="sun" /></button>
                            <button type="button" x-on:click="setTheme('dark')" x-bind:class="themeMode === 'dark' ? 'is-selected' : ''" x-bind:aria-pressed="themeMode === 'dark'" aria-label="المظهر الداكن"><x-admin.icon name="moon" /></button>
                            <button type="button" x-on:click="setTheme('system')" x-bind:class="themeMode === 'system' ? 'is-selected' : ''" x-bind:aria-pressed="themeMode === 'system'" aria-label="مظهر النظام"><x-admin.icon name="system" /></button>
                        </div>

                        <div class="relative" x-on:click.outside="accountOpen = false">
                            <button type="button" class="admin-account-trigger" x-on:click="accountOpen = !accountOpen; themeOpen = false" aria-label="قائمة الحساب" aria-haspopup="menu" x-bind:aria-expanded="accountOpen">
                                <span class="admin-avatar">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}</span>
                                <span class="admin-account-copy"><strong>{{ auth()->user()->name }}</strong><small>{{ auth()->user()->roles->pluck('name')->join('، ') }}</small></span>
                                <x-admin.icon name="chevron" class="admin-account-chevron" />
                            </button>
                            <div x-cloak x-show="accountOpen" x-transition class="admin-popover admin-account-popover" role="menu">
                                <div class="admin-account-summary"><span class="admin-avatar">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}</span><div><strong>{{ auth()->user()->name }}</strong><small dir="ltr">{{ auth()->user()->email }}</small></div></div>
                                @can('settings.manage')<a href="{{ route('admin.settings.index') }}" wire:navigate role="menuitem"><x-admin.icon name="settings" /> تفضيلات الحساب</a>@endcan
                                <a href="{{ route('storefront.home') }}" role="menuitem"><x-admin.icon name="store" /> عرض المتجر</a>
                                <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit" role="menuitem"><x-admin.icon name="logout" /> تسجيل الخروج</button></form>
                            </div>
                        </div>
                    </div>
                </div>
            </header>

            <main class="admin-content">
                {{ $slot }}
            </main>
        </div>
        <x-admin.toasts />
        <x-admin.confirm-dialog />
    </div>
    @livewireScripts
</body>
</html>
