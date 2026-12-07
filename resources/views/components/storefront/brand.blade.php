@props(['monogram' => false])

@php
    $assetBase = 'images/branding/KOKILO-Brand-Assets/';
    $purple = asset($assetBase.($monogram ? 'kok-monogram-purple.png' : 'kokilo-logo-purple.png'));
    $ivory = asset($assetBase.($monogram ? 'kok-monogram-ivory.png' : 'kokilo-logo-ivory.png'));
@endphp

<span {{ $attributes->class([$monogram ? 'store-brand-monogram' : 'store-brand-wordmark']) }}>
    <img class="store-brand-asset store-brand-asset--purple" src="{{ $purple }}" alt="{{ $monogram ? 'KOK' : 'KOKILO — كوكيلو' }}" width="{{ $monogram ? 239 : 1549 }}" height="{{ $monogram ? 193 : 581 }}">
    <img class="store-brand-asset store-brand-asset--ivory" src="{{ $ivory }}" alt="" aria-hidden="true" width="{{ $monogram ? 239 : 1549 }}" height="{{ $monogram ? 193 : 581 }}">
</span>
