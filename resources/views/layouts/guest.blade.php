@php
    $loginBrandSettings = app(\App\Services\StorefrontSettings::class);
    $loginBrandName = $loginBrandSettings->get('brand.name.ar') ?: $loginBrandSettings->get('store.name', config('app.name'));
    $loginBrandMark = $loginBrandSettings->get('brand.icon_url') ?: $loginBrandSettings->get('brand.primary_logo_url');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->isLocale('ar') ? 'rtl' : 'ltr' }}" @if(config('kokshoping.installation') === 'branch2') data-installation="branch2" @endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#F6F3EB">
    <link rel="icon" href="{{ asset('images/branding/KOKILO-Brand-Assets/favicon.ico') }}" sizes="any">
    <title>{{ $title ?? 'تسجيل الدخول' }} · {{ $loginBrandName }}</title>
    <x-theme-initializer :light-color="config('kokshoping.installation') === 'branch2' ? '#F5F6F9' : '#f3f2ef'" :dark-color="config('kokshoping.installation') === 'branch2' ? '#050608' : '#15171b'" />
    @vite(['resources/css/app.css', 'resources/css/admin-liquid-gold.css', 'resources/js/app.js'])
    @if(config('kokshoping.installation') === 'branch2')
        @vite('resources/css/branch2-navy-champagne.css')
    @endif
    @livewireStyles
</head>
<body class="admin-login">
    <main class="grid min-h-screen place-items-center px-4 py-10">
        {{ $slot }}
    </main>
    @livewireScripts
</body>
</html>
