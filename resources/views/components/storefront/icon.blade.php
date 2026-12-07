@props(['name'])

<svg {{ $attributes->class('store-icon') }} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    @switch($name)
        @case('menu')
            <path d="M4 7h16M4 12h16M4 17h16" />
            @break
        @case('search')
            <circle cx="11" cy="11" r="6.5" /><path d="m16 16 4 4" />
            @break
        @case('cart')
            <path d="M3 4h2l1.6 9.2a2 2 0 0 0 2 1.7h7.8a2 2 0 0 0 2-1.6L20 7H6" /><circle cx="9" cy="19" r="1" /><circle cx="17" cy="19" r="1" />
            @break
        @case('close')
            <path d="m6 6 12 12M18 6 6 18" />
            @break
        @case('sun')
            <circle cx="12" cy="12" r="3.5" /><path d="M12 2v2M12 20v2M4.93 4.93l1.42 1.42M17.65 17.65l1.42 1.42M2 12h2M20 12h2M4.93 19.07l1.42-1.42M17.65 6.35l1.42-1.42" />
            @break
        @case('moon')
            <path d="M20.4 15.4A8 8 0 0 1 8.6 3.6 8.5 8.5 0 1 0 20.4 15.4Z" />
            @break
        @case('eclipse')
            <circle cx="12" cy="12" r="8" /><path d="M15.4 4.8a8 8 0 0 0 0 14.4" /><path d="M20.8 3.2v2.4M19.6 4.4H22" />
            @break
        @case('monitor')
            <rect x="3" y="4" width="18" height="13" rx="2" /><path d="M8 21h8M12 17v4" />
            @break
        @case('arrow')
            <path d="M19 12H5m6-6-6 6 6 6" />
            @break
        @case('chevron')
            <path d="m15 18-6-6 6-6" />
            @break
        @case('filter')
            <path d="M4 6h16M7 12h10M10 18h4" />
            @break
        @case('grid')
            <rect x="4" y="4" width="6" height="6" rx="1" /><rect x="14" y="4" width="6" height="6" rx="1" /><rect x="4" y="14" width="6" height="6" rx="1" /><rect x="14" y="14" width="6" height="6" rx="1" />
            @break
        @case('home')
            <path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z" />
            @break
        @case('tag')
            <path d="M20 13 13 20 4 11V4h7z" /><circle cx="8" cy="8" r="1" />
            @break
        @case('chevron-down')
            <path d="m6 9 6 6 6-6" />
            @break
        @case('image')
            <rect x="3" y="4" width="18" height="16" rx="2" /><circle cx="9" cy="10" r="1.5" /><path d="m4 17 5-5 4 4 2-2 5 4" />
            @break
        @case('truck')
            <path d="M3 6h11v10H3zM14 10h4l3 3v3h-7z" /><circle cx="7" cy="18" r="1.5" /><circle cx="18" cy="18" r="1.5" />
            @break
        @case('shield')
            <path d="M12 3 5 6v5c0 4.6 2.8 8.2 7 10 4.2-1.8 7-5.4 7-10V6z" /><path d="m9 12 2 2 4-4" />
            @break
        @case('check')
            <path d="m5 12 4 4L19 6" />
            @break
        @case('package')
            <path d="m4 7 8-4 8 4-8 4zM4 7v10l8 4 8-4V7M12 11v10" />
            @break
        @case('phone')
            <path d="M7 3H4.5A1.5 1.5 0 0 0 3 4.5C3 13.6 10.4 21 19.5 21a1.5 1.5 0 0 0 1.5-1.5V17l-4-1-1.2 2a14 14 0 0 1-9.8-9.8L8 7z" />
            @break
        @case('location')
            <path d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 1 1 16 0Z" /><circle cx="12" cy="10" r="2.5" />
            @break
        @default
            <circle cx="12" cy="12" r="8" />
    @endswitch
</svg>
