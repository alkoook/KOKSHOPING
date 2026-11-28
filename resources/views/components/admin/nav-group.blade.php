@props(['name', 'title', 'active' => false])

<section {{ $attributes->class(['admin-nav-group', 'is-active' => $active]) }} data-nav-group="{{ $name }}">
    <button type="button" class="admin-nav-group-trigger" x-on:click="toggleNavGroup('{{ $name }}')" x-bind:aria-expanded="isNavGroupOpen('{{ $name }}', {{ $active ? 'true' : 'false' }})" aria-controls="admin-nav-group-{{ $name }}">
        <span class="admin-nav-group-label">{{ $title }}</span>
        <x-admin.icon name="chevron" class="admin-nav-group-chevron" />
    </button>
    <div id="admin-nav-group-{{ $name }}" class="admin-nav-group-items" x-show="isNavGroupOpen('{{ $name }}', {{ $active ? 'true' : 'false' }})" x-transition:enter="transition duration-200 ease-out" x-transition:enter-start="-translate-y-1 opacity-0" x-transition:enter-end="translate-y-0 opacity-100" x-transition:leave="transition duration-150 ease-in" x-transition:leave-start="translate-y-0 opacity-100" x-transition:leave-end="-translate-y-1 opacity-0">
        {{ $slot }}
    </div>
</section>
