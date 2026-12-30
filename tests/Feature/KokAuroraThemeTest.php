<?php

test('storefront theme initializer runs before the stylesheets with isolated persisted mode', function () {
    $response = $this->get(route('storefront.home'))->assertOk();
    $content = $response->getContent();
    $stylesheetPosition = strpos($content, 'data-navigate-track="reload"');

    expect(strpos($content, "const key = 'kokshopping-store-theme';"))
        ->toBeLessThan($stylesheetPosition)
        ->and($content)->toContain('localStorage.setItem(key, theme)')
        ->and($content)->toContain('document.documentElement.dataset.storeTheme = theme;')
        ->and($content)->toContain("localStorage.getItem('kokshopping-theme')");
});

test('storefront theme toggle renders three accessible choices with selected state', function () {
    $this->get(route('storefront.home'))
        ->assertOk()
        ->assertSee('class="store-theme-control"', false)
        ->assertSee('aria-label="ضوء القمر"', false)
        ->assertSee('aria-label="سحر الليل"', false)
        ->assertSee('aria-label="كسوف اللافندر"', false)
        ->assertSee('x-bind:aria-pressed=', false)
        ->assertSee("window.KokStoreTheme.setMode('midnight')", false);
});

test('storefront pages retain the customer theme and do not load the admin theme initializer', function () {
    foreach ([route('storefront.home'), route('storefront.tracking')] as $url) {
        $this->get($url)
            ->assertOk()
            ->assertSee('class="storefront-body"', false)
            ->assertSee("const key = 'kokshopping-store-theme';", false)
            ->assertDontSee('window.KokTheme = Object.freeze(', false);
    }
});

test('three storefront themes expose their approved tokens and self hosted typography', function () {
    $css = file_get_contents(resource_path('css/app.css'));
    $layout = file_get_contents(resource_path('views/layouts/store.blade.php'));

    foreach ([
        "html[data-store-theme='moonlight'] .storefront-body",
        "html[data-store-theme='midnight'] .storefront-body",
        "html[data-store-theme='eclipse'] .storefront-body",
        '--kok-bg: #F7F4EC;', '--kok-bg: #130926;', '--kok-bg: #E7DFF3;',
        '--kok-accent: #3B1877;', '--kok-surface-2: #DED5F6;', '--kok-secondary: #D8C39E;',
        "font-family: 'Readex Pro'", "font-family: 'Plus Jakarta Sans'",
        '.storefront-body .store-theme-option.is-active',
    ] as $token) {
        expect($css)->toContain($token);
    }

    expect($layout)
        ->toContain("const key = 'kokshopping-store-theme';")
        ->toContain("dark: 'midnight', crimson: 'midnight', lime: 'eclipse', royal: 'eclipse', light: 'moonlight'")
        ->toContain("const isDark = theme === 'midnight' || (branchTwo && theme === 'eclipse');")
        ->toContain("document.documentElement.classList.toggle('dark', isDark)");
});
