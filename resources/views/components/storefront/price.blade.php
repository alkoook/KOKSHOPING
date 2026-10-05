@props(['amount', 'currency' => 'USD', 'compareAt' => null, 'size' => 'base'])

<div {{ $attributes->class(['store-price', 'store-price-large' => $size === 'large']) }} dir="ltr">
    <strong>{{ number_format((float) $amount, 2) }} <small>{{ $currency }}</small></strong>
    @if($compareAt !== null && bccomp((string) $compareAt, (string) $amount, 4) > 0)
        <del>{{ number_format((float) $compareAt, 2) }}</del>
    @endif
</div>
