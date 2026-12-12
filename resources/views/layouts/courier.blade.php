<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#F6F3EB">
    <link rel="icon" href="{{ asset('images/branding/KOKILO-Brand-Assets/favicon.ico') }}" sizes="any">
    <title>{{ $title ?? 'بوابة المندوب' }} · كوكيلو</title>
    <x-theme-initializer :default-mode="auth()->user()->theme ?? 'system'" :server-mode="true" />
    @vite(['resources/css/app.css', 'resources/css/admin-liquid-gold.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="admin-body">
    <div class="mx-auto min-h-screen max-w-3xl px-4 pb-20 pt-4 sm:px-6">
        <header class="kok-card mb-5 flex items-center justify-between gap-3 p-4">
            <a href="{{ route('courier.index') }}" class="font-bold">كوكيلو · التوصيل</a>
            <form method="POST" action="{{ route('logout') }}">@csrf<button class="kok-btn kok-btn-secondary">تسجيل الخروج</button></form>
        </header>
        <main>{{ $slot }}</main>
    </div>
    <x-admin.toasts />
    <x-admin.confirm-dialog />
    @livewireScripts
</body>
</html>
