@props(['href', 'active' => false, 'icon' => '•'])

<a href="{{ $href }}" wire:navigate title="{{ trim(strip_tags($slot)) }}" @class([
    'group flex min-h-11 items-center gap-3 rounded-xl px-3 text-sm font-bold transition-colors',
    'bg-gold-500/12 text-[var(--kok-accent-strong)]' => $active,
    'text-[var(--kok-muted)] hover:bg-[var(--kok-surface-muted)] hover:text-[var(--kok-text)]' => ! $active,
])>
    <span class="grid size-7 shrink-0 place-items-center text-base" aria-hidden="true">{{ $icon }}</span>
    <span x-show="!collapsed" class="truncate">{{ $slot }}</span>
</a>
