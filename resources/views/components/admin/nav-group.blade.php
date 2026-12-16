@props(['name', 'title', 'active' => false, 'icon' => 'dashboard'])

<section {{ $attributes->class(['admin-nav-group', 'is-active' => $active]) }} data-nav-group="{{ $name }}">
    <button type="button" class="admin-nav-group-trigger" x-on:click="toggleNavGroup('{{ $name }}')" x-bind:aria-expanded="(collapsed && viewportWidth >= 1024) || isNavGroupOpen('{{ $name }}')" aria-controls="admin-nav-group-{{ $name }}">
        <span class="admin-nav-group-label"><x-admin.icon :name="$icon" />{{ $title }}</span>
        <x-admin.icon name="chevron" class="admin-nav-group-chevron" />
    </button>
    <div id="admin-nav-group-{{ $name }}" class="admin-nav-group-items" x-bind:class="{ 'is-expanded': (collapsed && viewportWidth >= 1024) || isNavGroupOpen('{{ $name }}') }" x-bind:aria-hidden="!((collapsed && viewportWidth >= 1024) || isNavGroupOpen('{{ $name }}'))" x-bind:inert="!((collapsed && viewportWidth >= 1024) || isNavGroupOpen('{{ $name }}'))">
        <div class="admin-nav-group-items-inner">{{ $slot }}</div>
    </div>
</section>
