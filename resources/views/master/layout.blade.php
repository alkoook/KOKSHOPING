<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · KOKILO</title>
    <script>try { const mode = localStorage.getItem('kokilo-master-theme') || 'system'; document.documentElement.dataset.theme = mode; document.documentElement.classList.toggle('dark', mode === 'dark' || (mode === 'system' && matchMedia('(prefers-color-scheme: dark)').matches)); } catch (_) {}</script>
    @vite('resources/css/app.css')
    <style>
        :root { color-scheme: light; --master-bg: #f5f6f9; --master-surface: #fff; --master-soft: #f9fafc; --master-sidebar: #ebf0f6; --master-text: #1a2230; --master-muted: #626e80; --master-border: #dce3ec; --master-strong-border: #c4cfdd; --master-primary: #1b365d; --master-primary-hover: #122642; --master-accent: #8a6826; --master-gold-soft: #fbf4e6; --master-info: #255d96; --master-warn: #8a5b00; --master-warn-bg: #fdf5e4; --master-success: #1e6f4e; --master-danger: #b42318; --master-focus: #336699; }
        :root.dark { color-scheme: dark; --master-bg: #050608; --master-surface: #111318; --master-soft: #171a21; --master-sidebar: #0b0d12; --master-text: #f5f7fa; --master-muted: #9fa7b5; --master-border: #26282e; --master-strong-border: #363a45; --master-primary: #5885c2; --master-primary-hover: #7099d0; --master-accent: #f6dc96; --master-gold-soft: #241f13; --master-info: #60a5fa; --master-warn: #f5c451; --master-warn-bg: #241c0b; --master-success: #4ade80; --master-danger: #f87171; --master-focus: #f6dc96; }
        body { margin: 0; background: var(--master-bg); color: var(--master-text); font-family: 'Readex Pro', sans-serif; }
        .master-shell { max-width: 88rem; margin-inline: auto; padding: 1.5rem; }
        .master-header { display: flex; justify-content: space-between; align-items: center; gap: 1rem; padding-block: 1rem 2rem; border-block-end: 1px solid var(--master-border); margin-block-end: 2rem; }
        .master-brand { font-size: 1.25rem; font-weight: 800; color: var(--master-accent); letter-spacing: .03em; }
        .master-panel { background: var(--master-surface); border: 1px solid var(--master-border); border-radius: 1rem; padding: 1.5rem; }
        .master-muted { color: var(--master-muted); }
        .master-action { display: inline-flex; align-items: center; justify-content: center; border: 0; border-radius: .6rem; padding: .7rem 1rem; background: #1b365d; color: #fff; font-weight: 700; cursor: pointer; }
        .master-action:hover { background: #122642; }
        :root.dark .master-action { background: #24487a; color: #f5f7fa; }
        :root.dark .master-action:hover { background: #32609e; }
        .master-action:focus-visible, input:focus-visible, select:focus-visible, a:focus-visible, button:focus-visible { outline: 3px solid var(--master-focus); outline-offset: 3px; }
        .master-input { width: 100%; padding: .7rem; border: 1px solid var(--master-strong-border); border-radius: .6rem; color: var(--master-text); background: var(--master-surface); }
        .master-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 15rem), 1fr)); gap: 1rem; }
        .master-unavailable { color: var(--master-muted); font-weight: 600; }
        .master-actions { display: flex; align-items: center; gap: .75rem; }
        .master-theme { display: flex; gap: .25rem; border: 1px solid var(--master-border); border-radius: .65rem; padding: .2rem; }
        .master-theme button { color: var(--master-muted); border-radius: .45rem; padding: .45rem .7rem; font-size: .75rem; }
        .master-theme button[aria-pressed="true"] { color: var(--master-text); background: var(--master-soft); font-weight: 700; }
        .master-page-head,.master-section-head,.master-branch-head { display: flex; align-items: center; justify-content: space-between; gap: 1rem; }
        .master-page-head h1 { font-size: clamp(1.7rem, 3vw, 2.4rem); font-weight: 800; }
        .master-section { margin-block-start: 2rem; }
        .master-section h2 { font-size: 1.25rem; font-weight: 800; margin-block-end: 1rem; }
        .master-section h3 { font-size: 1rem; font-weight: 700; }
        .master-section h4 { color: var(--master-muted); font-size: .85rem; margin-block: 1rem .25rem; }
        .master-filters { display: flex; align-items: end; gap: .85rem; flex-wrap: wrap; margin-block-start: 1.5rem; }
        .master-filters label { flex: 1 1 9rem; font-size: .8rem; font-weight: 600; }
        .master-filter-note { margin-inline-start: auto; font-size: .8rem; }
        .master-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 12rem), 1fr)); gap: .8rem; }
        .master-kpi { background: var(--master-surface); border: 1px solid var(--master-border); border-radius: .9rem; padding: 1.2rem; display: grid; gap: .7rem; }
        .master-kpi h3 { color: var(--master-muted); font-size: .8rem; }
        .master-kpi strong { font-size: clamp(1.15rem, 2vw, 1.6rem); font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
        .master-kpi small { color: var(--master-accent); font-weight: 700; }
        .master-data-list { display: grid; gap: .55rem; margin-block-start: .9rem; font-size: .85rem; }
        .master-data-list li,.master-data-list div { display: flex; justify-content: space-between; gap: 1rem; border-block-end: 1px solid var(--master-border); padding-block: .45rem; }
        .master-data-list strong,.master-data-list dd { font-variant-numeric: tabular-nums; text-align: end; }
        .master-data-list span,.master-data-list dt { color: var(--master-muted); }
        .master-chart { display: grid; gap: 1rem; }
        .master-chart-row { display: grid; grid-template-columns: 7rem minmax(0,1fr) 11rem; align-items: center; gap: 1rem; font-size: .85rem; }
        .master-chart-row strong { text-align: end; font-variant-numeric: tabular-nums; }
        .master-chart-track { height: .75rem; background: var(--master-soft); border-radius: 999px; overflow: hidden; }
        .master-chart-track span { display: block; height: 100%; border-radius: inherit; background: #c8a15a; }
        .master-chart-row:nth-child(even) .master-chart-track span { background: #336699; }
        .master-state { border-radius: 999px; padding: .3rem .6rem; font-size: .7rem; font-weight: 700; }
        .master-state-online { color: var(--master-success); background: var(--master-soft); }
        .master-state-stale { color: var(--master-warn); background: var(--master-warn-bg); }
        .master-state-offline { color: var(--master-danger); background: var(--master-soft); }
        .master-branch { min-width: 0; }
        .master-branch .master-muted { font-size: .8rem; }
        .master-warning,.master-alert { background: var(--master-warn-bg); color: var(--master-warn); border: 1px solid var(--master-strong-border); border-radius: .7rem; padding: .8rem 1rem; margin-block-start: 1rem; font-size: .85rem; }
        .master-link { display: inline-flex; margin-block-start: 1.5rem; border: 1px solid var(--master-primary); border-radius: .6rem; padding: .65rem .9rem; color: var(--master-primary); font-size: .85rem; font-weight: 700; }
        .master-link:hover { background: var(--master-soft); }
        ::selection { background: #d3e1f2; color: #1a2230; }
        :root.dark ::selection { background: #24487a; color: #f5f7fa; }
        @media (max-width: 640px) { .master-shell { padding: 1rem; } .master-header { padding-block: .5rem 1.25rem; margin-block-end: 1rem; flex-wrap: wrap; } .master-actions { width: 100%; justify-content: space-between; } .master-page-head,.master-section-head { align-items: start; flex-direction: column; } .master-chart-row { grid-template-columns: 1fr; gap: .4rem; } .master-chart-row strong { text-align: start; } }
    </style>
</head>
<body>
    <div class="master-shell">
        <header class="master-header">
            <span class="master-brand" lang="en">KOKILO</span>
            <div class="master-actions">
                <div class="master-theme" role="group" aria-label="مظهر الواجهة">
                    <button type="button" data-master-theme="light">فاتح</button>
                    <button type="button" data-master-theme="dark">داكن</button>
                    <button type="button" data-master-theme="system">النظام</button>
                </div>
                @auth
                    <form method="post" action="{{ route('logout') }}">@csrf <button class="master-action" type="submit">تسجيل الخروج</button></form>
                @endauth
            </div>
        </header>
        <main>@yield('content')</main>
    </div>
    <script>
        (() => {
            const system = matchMedia('(prefers-color-scheme: dark)');
            const apply = mode => {
                document.documentElement.dataset.theme = mode;
                document.documentElement.classList.toggle('dark', mode === 'dark' || (mode === 'system' && system.matches));
                document.querySelectorAll('[data-master-theme]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.masterTheme === mode)));
            };
            document.querySelectorAll('[data-master-theme]').forEach(button => button.addEventListener('click', () => {
                try { localStorage.setItem('kokilo-master-theme', button.dataset.masterTheme); } catch (_) {}
                apply(button.dataset.masterTheme);
            }));
            system.addEventListener('change', () => {
                if (document.documentElement.dataset.theme === 'system') apply('system');
            });
            apply(document.documentElement.dataset.theme || 'system');
        })();
    </script>
</body>
</html>
