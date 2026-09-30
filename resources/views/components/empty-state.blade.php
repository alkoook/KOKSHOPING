@props(['title', 'description'])

<div class="grid min-h-52 place-items-center px-6 py-10 text-center">
    <div class="max-w-md space-y-2">
        <div class="mx-auto grid size-11 place-items-center rounded-full bg-gold-500/10 text-gold-600">◇</div>
        <h3 class="font-black">{{ $title }}</h3>
        <p class="text-sm leading-6 text-[var(--kok-muted)]">{{ $description }}</p>
    </div>
</div>
