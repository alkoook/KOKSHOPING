@props(['name'])

<svg {{ $attributes->class('admin-icon') }} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    @switch($name)
        @case('bell') <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9ZM10 21h4" /> @break
        @case('dashboard') <path d="M4 4h6v6H4zM14 4h6v10h-6zM4 14h6v6H4zM14 18h6v2h-6z" /> @break
        @case('orders') <path d="M6 3h12l2 5-2 13H6L4 8zM4 8h16M9 12h6" /> @break
        @case('sales') <path d="M4 18 10 12l4 4 6-8M15 8h5v5" /> @break
        @case('products') <path d="m4 7 8-4 8 4-8 4zM4 7v10l8 4 8-4V7M12 11v10" /> @break
        @case('categories') <path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z" /> @break
        @case('catalog') <path d="M5 4h14v16H5zM9 4v16M13 8h3M13 12h3" /> @break
        @case('inventory') <path d="M3 7h18M5 7l1 13h12l1-13M9 11v5M15 11v5M8 3h8l2 4H6z" /> @break
        @case('purchases') <path d="M20 7 9 18l-5-5M14 4h6v6" /> @break
        @case('suppliers') <path d="M3 7h11v9H3zM14 10h4l3 3v3h-7zM7 19a2 2 0 1 0 0-4 2 2 0 0 0 0 4ZM18 19a2 2 0 1 0 0-4 2 2 0 0 0 0 4Z" /> @break
        @case('expenses') <path d="M4 12h16M12 4v16" /> @break
        @case('reports') <path d="M5 20V10M12 20V4M19 20v-7" /> @break
        @case('customers') <path d="M16 20v-2a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v2M9.5 10a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7ZM17 8a3 3 0 0 1 0 6M21 20v-2a4 4 0 0 0-3-3.87" /> @break
        @case('users') <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM19 8v6M22 11h-6" /> @break
        @case('audit') <path d="M12 3 5 6v5c0 4.5 2.8 8.1 7 10 4.2-1.9 7-5.5 7-10V6zM9 12l2 2 4-4" /> @break
        @case('settings') <circle cx="12" cy="12" r="3" /><path d="M19.4 15a1.7 1.7 0 0 0 .34 1.88l.06.06-2.83 2.83-.06-.06a1.7 1.7 0 0 0-1.88-.34 1.7 1.7 0 0 0-1 1.55V21h-4v-.08a1.7 1.7 0 0 0-1-1.55 1.7 1.7 0 0 0-1.88.34l-.06.06-2.83-2.83.06-.06A1.7 1.7 0 0 0 4.6 15a1.7 1.7 0 0 0-1.55-1H3v-4h.08a1.7 1.7 0 0 0 1.55-1 1.7 1.7 0 0 0-.34-1.88l-.06-.06 2.83-2.83.06.06A1.7 1.7 0 0 0 9 4.6a1.7 1.7 0 0 0 1-1.55V3h4v.08a1.7 1.7 0 0 0 1 1.55 1.7 1.7 0 0 0 1.88-.34l.06-.06 2.83 2.83-.06.06A1.7 1.7 0 0 0 19.4 9a1.7 1.7 0 0 0 1.55 1H21v4h-.08a1.7 1.7 0 0 0-1.52 1Z" /> @break
        @case('search') <circle cx="11" cy="11" r="6.5" /><path d="m16 16 4 4" /> @break
        @case('panel') <path d="M4 4h16v16H4zM9 4v16M7 9l-2 3 2 3" /> @break
        @case('menu') <path d="M4 7h16M4 12h16M4 17h16" /> @break
        @case('close') <path d="m6 6 12 12M18 6 6 18" /> @break
        @case('sun') <circle cx="12" cy="12" r="3.5" /><path d="M12 2v2M12 20v2M4.93 4.93l1.42 1.42M17.65 17.65l1.42 1.42M2 12h2M20 12h2M4.93 19.07l1.42-1.42M17.65 6.35l1.42-1.42" /> @break
        @case('moon') <path d="M20.4 15.4A8 8 0 0 1 8.6 3.6 8.5 8.5 0 1 0 20.4 15.4Z" /> @break
        @case('system') <rect x="3" y="4" width="18" height="13" rx="2" /><path d="M8 21h8M12 17v4" /> @break
        @case('store') <path d="M4 10v10h16V10M3 4h18l-2 6a3 3 0 0 1-5 1 3 3 0 0 1-4 0 3 3 0 0 1-5-1z" /> @break
        @case('logout') <path d="M10 17l5-5-5-5M15 12H3M14 4h6v16h-6" /> @break
        @case('chevron') <path d="m9 18 6-6-6-6" /> @break
        @default <circle cx="12" cy="12" r="8" />
    @endswitch
</svg>
