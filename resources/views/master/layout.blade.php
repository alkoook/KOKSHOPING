<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · KOKILO</title>
    @vite('resources/css/app.css')
    <style>
        :root { color-scheme: light; --master-bg: #f5f6f9; --master-surface: #fff; --master-text: #1a2230; --master-muted: #626e80; --master-border: #c4cfdd; --master-primary: #1b365d; --master-accent: #8a6826; }
        @media (prefers-color-scheme: dark) { :root { color-scheme: dark; --master-bg: #050608; --master-surface: #111318; --master-text: #f5f7fa; --master-muted: #9fa7b5; --master-border: #363a45; --master-primary: #5885c2; --master-accent: #f6dc96; } }
        body { margin: 0; background: var(--master-bg); color: var(--master-text); font-family: 'Readex Pro', sans-serif; }
        .master-shell { max-width: 76rem; margin-inline: auto; padding: 1.5rem; }
        .master-header { display: flex; justify-content: space-between; align-items: center; gap: 1rem; padding-block: 1rem 2rem; }
        .master-brand { font-size: 1.25rem; font-weight: 800; color: var(--master-primary); letter-spacing: .03em; }
        .master-panel { background: var(--master-surface); border: 1px solid var(--master-border); border-radius: 1rem; padding: 1.5rem; }
        .master-muted { color: var(--master-muted); }
        .master-action { display: inline-flex; align-items: center; justify-content: center; border: 0; border-radius: .6rem; padding: .7rem 1rem; background: #1b365d; color: #fff; font-weight: 700; cursor: pointer; }
        .master-action:hover { background: #122642; }
        .master-action:focus-visible, input:focus-visible { outline: 3px solid var(--master-primary); outline-offset: 3px; }
        .master-input { width: 100%; padding: .7rem; border: 1px solid var(--master-border); border-radius: .6rem; color: var(--master-text); background: var(--master-surface); }
        .master-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 15rem), 1fr)); gap: 1rem; }
        .master-unavailable { color: var(--master-muted); font-weight: 600; }
        @media (max-width: 480px) { .master-shell { padding: 1rem; } .master-header { padding-block: .5rem 1.25rem; } }
    </style>
</head>
<body>
    <div class="master-shell">
        <header class="master-header">
            <span class="master-brand" lang="en">KOKILO</span>
            @auth
                <form method="post" action="{{ route('logout') }}">@csrf <button class="master-action" type="submit">تسجيل الخروج</button></form>
            @endauth
        </header>
        <main>@yield('content')</main>
    </div>
</body>
</html>
