<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->isLocale('ar') ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'لوحة الإدارة' }} · KOKSHOPING</title>
    <script>(()=>{const selected=localStorage.getItem('kok-theme')||@js(auth()->user()->theme||'system');document.documentElement.classList.toggle('dark',selected==='dark'||(selected==='system'&&matchMedia('(prefers-color-scheme: dark)').matches));})();</script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body x-data="{ drawer: false, collapsed: localStorage.getItem('kok-sidebar') === 'collapsed' }" x-on:keydown.escape.window="drawer = false">
    <div class="min-h-screen lg:grid lg:grid-cols-[auto_1fr]">
        <div x-cloak x-show="drawer" x-transition.opacity class="fixed inset-0 z-40 bg-black/55 lg:hidden" x-on:click="drawer = false"></div>
        <aside
            x-bind:class="[drawer ? 'translate-x-0' : (document.documentElement.dir === 'rtl' ? 'translate-x-full lg:translate-x-0' : '-translate-x-full lg:translate-x-0'), collapsed ? 'lg:w-20' : 'lg:w-72']"
            class="fixed inset-y-0 start-0 z-50 flex w-72 flex-col border-e bg-[var(--kok-surface)] transition-[width,transform] duration-200 lg:sticky lg:top-0 lg:h-screen"
        >
            <div class="flex h-18 items-center justify-between border-b px-5">
                <a href="{{ route('admin.dashboard') }}" wire:navigate class="flex min-w-0 items-center gap-3">
                    <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-gold-500 font-black text-zinc-950">K</span>
                    <span x-show="!collapsed" class="truncate text-sm font-black tracking-[.16em]">KOKSHOPING</span>
                </a>
                <button type="button" class="kok-btn kok-btn-secondary size-9 p-0 lg:hidden" x-on:click="drawer = false" aria-label="إغلاق القائمة">×</button>
            </div>

            <nav class="flex-1 space-y-6 overflow-y-auto px-3 py-5">
                <div class="space-y-1">
                    <p x-show="!collapsed" class="px-3 pb-2 text-[.65rem] font-bold uppercase tracking-widest text-[var(--kok-muted)]">نظرة عامة</p>
                    @can('dashboard.view') <x-nav-link :href="route('admin.dashboard')" :active="request()->routeIs('admin.dashboard')" icon="◈">لوحة القيادة</x-nav-link> @endcan
                </div>
                <div class="space-y-1">
                    <p x-show="!collapsed" class="px-3 pb-2 text-[.65rem] font-bold uppercase tracking-widest text-[var(--kok-muted)]">الكتالوج والمخزون</p>
                    @can('catalog.view') <x-nav-link :href="route('admin.products.index')" :active="request()->routeIs('admin.products.*')" icon="◇">المنتجات</x-nav-link> @endcan
                    @can('categories.manage') <x-nav-link :href="route('admin.categories.index')" :active="request()->routeIs('admin.categories.*')" icon="⌘">التصنيفات</x-nav-link> @endcan
                    @canany(['brands.manage', 'attributes.manage']) <x-nav-link :href="route('admin.catalog.master-data')" :active="request()->routeIs('admin.catalog.*')" icon="◫">بيانات الكتالوج</x-nav-link> @endcanany
                    @can('inventory.view') <x-nav-link :href="route('admin.inventory.index')" :active="request()->routeIs('admin.inventory.*')" icon="▦">المخزون</x-nav-link> @endcan
                </div>
                <div class="space-y-1">
                    <p x-show="!collapsed" class="px-3 pb-2 text-[.65rem] font-bold uppercase tracking-widest text-[var(--kok-muted)]">العمليات</p>
                    @can('orders.view') <x-nav-link :href="route('admin.orders.index')" :active="request()->routeIs('admin.orders.*')" icon="◎">الطلبات</x-nav-link> @endcan
                    @can('sales.view') <x-nav-link :href="route('admin.sales.index')" :active="request()->routeIs('admin.sales.*')" icon="↗">المبيعات</x-nav-link> @endcan
                    @can('purchases.view') <x-nav-link :href="route('admin.purchases.index')" :active="request()->routeIs('admin.purchases.*')" icon="↙">المشتريات</x-nav-link> @endcan
                    @can('expenses.manage') <x-nav-link :href="route('admin.expenses.index')" :active="request()->routeIs('admin.expenses.*')" icon="−">المصروفات</x-nav-link> @endcan
                    @can('reports.view') <x-nav-link :href="route('admin.reports.index')" :active="request()->routeIs('admin.reports.*')" icon="⌁">التقارير</x-nav-link> @endcan
                </div>
                <div class="space-y-1">
                    <p x-show="!collapsed" class="px-3 pb-2 text-[.65rem] font-bold uppercase tracking-widest text-[var(--kok-muted)]">العلاقات والإدارة</p>
                    @can('customers.manage') <x-nav-link :href="route('admin.customers.index')" :active="request()->routeIs('admin.customers.*')" icon="♙">العملاء</x-nav-link> @endcan
                    @can('suppliers.manage') <x-nav-link :href="route('admin.suppliers.index')" :active="request()->routeIs('admin.suppliers.*')" icon="♜">الموردون</x-nav-link> @endcan
                    @can('users.manage') <x-nav-link :href="route('admin.users.index')" :active="request()->routeIs('admin.users.*')" icon="♚">المستخدمون</x-nav-link> @endcan
                    @can('audit.view') <x-nav-link :href="route('admin.audit.index')" :active="request()->routeIs('admin.audit.*')" icon="◉">سجل التدقيق</x-nav-link> @endcan
                    @can('settings.manage') <x-nav-link :href="route('admin.settings.index')" :active="request()->routeIs('admin.settings.*')" icon="⚙">الإعدادات</x-nav-link> @endcan
                </div>
            </nav>

            <div class="hidden border-t p-3 lg:block">
                <button type="button" class="kok-btn kok-btn-secondary w-full" x-on:click="collapsed = !collapsed; localStorage.setItem('kok-sidebar', collapsed ? 'collapsed' : 'expanded')">
                    <span x-text="collapsed ? '‹' : '›'"></span><span x-show="!collapsed">طي القائمة</span>
                </button>
            </div>
        </aside>

        <div class="min-w-0">
            <header class="sticky top-0 z-30 flex h-18 items-center justify-between border-b bg-[color-mix(in_srgb,var(--kok-bg)_88%,transparent)] px-4 backdrop-blur-xl sm:px-7">
                <div class="flex min-w-0 items-center gap-3">
                    <button type="button" class="kok-btn kok-btn-secondary size-10 p-0 lg:hidden" x-on:click="drawer = true" aria-label="فتح القائمة">☰</button>
                    <div class="min-w-0">
                        <p class="truncate text-sm font-black">{{ $title ?? 'لوحة الإدارة' }}</p>
                        <p class="hidden text-[.68rem] text-[var(--kok-muted)] sm:block">إدارة العمليات بوضوح ودقة</p>
                    </div>
                </div>
                <livewire:admin.global-search />
                <div class="flex items-center gap-2">
                    <button type="button" class="kok-btn kok-btn-secondary size-10 p-0" x-data="{ dark: document.documentElement.classList.contains('dark') }" x-on:click="dark = !dark; document.documentElement.classList.toggle('dark', dark); localStorage.setItem('kok-theme', dark ? 'dark' : 'light')" x-bind:aria-label="dark ? 'تفعيل الوضع الفاتح' : 'تفعيل الوضع الداكن'">
                        <span x-text="dark ? '☀' : '◐'"></span>
                    </button>
                    <div class="hidden text-start sm:block">
                        <p class="text-xs font-extrabold">{{ auth()->user()->name }}</p>
                        <p class="text-[.65rem] text-[var(--kok-muted)]">{{ auth()->user()->roles->pluck('name')->join('، ') }}</p>
                    </div>
                    <form method="POST" action="{{ route('logout') }}">@csrf<button class="kok-btn kok-btn-secondary">خروج</button></form>
                </div>
            </header>

            <main class="mx-auto w-full max-w-[100rem] p-4 sm:p-7">
                @if (session('success'))
                    <div class="mb-5 rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-700 dark:text-emerald-300">{{ session('success') }}</div>
                @endif
                {{ $slot }}
            </main>
        </div>
    </div>
    @livewireScripts
</body>
</html>
