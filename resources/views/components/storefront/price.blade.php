@props(['amount', 'currency' => 'USD', 'compareAt' => null, 'size' => 'base'])

<div {{ $attributes->class(['flex flex-wrap items-baseline gap-2']) }} dir="ltr">
    <strong @class(['font-black text-[var(--kok-text)]', 'text-lg' => $size === 'base', 'text-3xl' => $size === 'large'])>{{ number_format((float) $amount, 2) }} <small class="text-[.62em] text-[var(--kok-muted)]">{{ $currency }}</small></strong>
    @if($compareAt !== null && bccomp((string) $compareAt, (string) $amount, 4) > 0)
        <del class="text-sm text-[var(--kok-muted)]">{{ number_format((float) $compareAt, 2) }}</del>
    @endif
</div>
