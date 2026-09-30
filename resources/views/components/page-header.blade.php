@props(['title', 'description' => null])

<div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
    <div class="space-y-1">
        <h1 class="text-2xl font-black tracking-tight sm:text-3xl">{{ $title }}</h1>
        @if ($description)<p class="max-w-2xl text-sm leading-6 text-[var(--kok-muted)]">{{ $description }}</p>@endif
    </div>
    @if (trim((string) $slot))<div class="flex flex-wrap gap-2">{{ $slot }}</div>@endif
</div>
