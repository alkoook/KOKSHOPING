<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->isLocale('ar') ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'KOKSHOPING' }} · KOKSHOPING</title>
    <script>document.documentElement.classList.toggle('dark',localStorage.getItem('kok-theme')==='dark'||(!localStorage.getItem('kok-theme')&&matchMedia('(prefers-color-scheme: dark)').matches));</script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body>
    <main class="grid min-h-screen place-items-center px-4 py-10">
        {{ $slot }}
    </main>
    @livewireScripts
</body>
</html>
