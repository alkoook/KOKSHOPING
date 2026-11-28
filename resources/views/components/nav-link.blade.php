@props(['href', 'active' => false, 'icon' => 'dashboard'])

<a href="{{ $href }}" wire:navigate data-tooltip="{{ trim(strip_tags($slot)) }}" x-bind:title="collapsed ? @js(trim(strip_tags($slot))) : null" @class(['admin-nav-link', 'is-active' => $active]) @if($active) aria-current="page" @endif>
    <span class="admin-nav-icon"><x-admin.icon :name="$icon" /></span>
    <span class="admin-nav-label">{{ $slot }}</span>
</a>
