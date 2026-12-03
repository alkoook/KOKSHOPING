<?php

use App\Models\User;
use Livewire\Livewire;

test('storefront theme initializer runs before the stylesheets and uses the signed in preference', function () {
    $user = User::factory()->create(['theme' => 'dark']);

    $response = $this->actingAs($user)->get(route('storefront.home'))->assertOk();
    $content = $response->getContent();
    $stylesheetPosition = strpos($content, 'data-navigate-track="reload"');

    expect(strpos($content, 'const serverMode = true;'))
        ->toBeLessThan($stylesheetPosition)
        ->and($content)->toContain("const serverDefault = 'dark';");
});

test('storefront theme toggle renders all accessible theme choices', function () {
    $this->get(route('storefront.home'))
        ->assertOk()
        ->assertSee('class="store-theme-control"', false)
        ->assertSee('aria-label="حسب الجهاز"', false)
        ->assertSee('aria-label="فاتح"', false)
        ->assertSee('aria-label="داكن"', false)
        ->assertSee('M8 21h8M12 17v4', false);
});

test('theme toggle persists signed in users preferences and dispatches browser synchronization', function () {
    $user = User::factory()->create(['theme' => 'system']);

    Livewire::actingAs($user)
        ->test('storefront.theme-toggle')
        ->call('setMode', 'dark')
        ->assertDispatched('kokshopping:theme-mode-saved', mode: 'dark');

    expect($user->fresh()->theme)->toBe('dark');
});

test('theme toggle accepts guest browser preferences without requiring authentication', function () {
    Livewire::test('storefront.theme-toggle')
        ->call('setMode', 'light')
        ->assertDispatched('kokshopping:theme-mode-saved', mode: 'light');
});

test('invalid theme toggle modes are rejected', function () {
    Livewire::test('storefront.theme-toggle')
        ->call('setMode', 'ultraviolet')
        ->assertHasErrors(['mode']);
});

test('storefront pages render for both explicit theme preferences', function () {
    foreach (['light', 'dark'] as $theme) {
        $user = User::factory()->create(['theme' => $theme]);
        $this->app['auth']->forgetGuards();

        foreach ([route('storefront.home'), route('storefront.tracking')] as $url) {
            $this->actingAs($user)
                ->get($url)
                ->assertOk()
                ->assertSee("const serverDefault = '".$theme."';", false)
                ->assertSee('class="storefront-body"', false);
        }
    }
});

test('Kok Aurora v2 storefront tokens and self-hosted typography are defined for both themes', function () {
    $css = file_get_contents(resource_path('css/app.css'));
    $initializer = file_get_contents(resource_path('views/components/theme-initializer.blade.php'));

    foreach ([
        '--bg: #FFF8F0;', '--surf: #FFFFFF;', '--surf2: #FFF0E0;', '--line: rgba(40, 30, 90, .10);',
        '--text: #1B1740;', '--mute: #5A567D;', '--pri: var(--kok-brand-primary, #4F46E5);', '--onpri: #FFFFFF;',
        '--acc: #FF6B4A;', '--onacc: #1B1740;', '--link: #4338CA;', '--ring: rgba(27, 23, 64, .35);',
        '--barbg: linear-gradient(90deg, #4F46E5, #7C3AED 55%, #FF6B4A);', '--barfg: #FFFFFF;',
        '--hero: linear-gradient(135deg, #E8E2FF 0%, #FFE2D4 58%, #FFF0B8 100%);',
        '--blob1: radial-gradient(circle, #A78BFA, transparent 70%);', '--blob2: radial-gradient(circle, #FF9B7B, transparent 70%);',
        '--aur: radial-gradient(600px 300px at 80% 0%, rgba(124, 92, 255, .14), transparent), radial-gradient(500px 300px at 10% 30%, rgba(255, 107, 74, .12), transparent);',
        '--shadow: 0 12px 32px rgba(79, 70, 229, .12);', '--glow: 0 6px 18px rgba(79, 70, 229, .30);',
        '--glass: rgba(255, 255, 255, .85);', '--glass2: rgba(255, 255, 255, .78);',
        '--font-sans: \'Readex Pro\', system-ui, sans-serif;', '--font-storefront: \'Readex Pro\', system-ui, sans-serif;',
        '--bg: #0C0A24;', '--surf: #17133A;', '--surf2: #1B1646;', '--line: rgba(255, 255, 255, .10);',
        '--text: #F1EFFF;', '--mute: #B9B5E0;', '--pri: var(--kok-brand-primary-dark, #8B8BFF);', '--onpri: #0C0A24;',
        '--acc: #FF7A5C;', '--onacc: #0C0A24;', '--link: #A9A9FF;', '--ring: rgba(241, 239, 255, .40);',
        '--barbg: linear-gradient(90deg, #3B2FB5, #6D28D9 55%, #E5533A);', '--barfg: #FFFFFF;',
        '--hero: linear-gradient(135deg, #2B1E86 0%, #4A1D80 55%, #7B2B55 100%);',
        '--blob1: radial-gradient(circle, #8B8BFF, transparent 70%);', '--blob2: radial-gradient(circle, #FF7A5C, transparent 70%);',
        '--aur: radial-gradient(600px 320px at 80% 0%, rgba(124, 92, 255, .38), transparent), radial-gradient(500px 300px at 10% 30%, rgba(255, 122, 92, .20), transparent);',
        '--shadow: 0 14px 40px rgba(0, 0, 0, .45), inset 0 1px 0 rgba(255, 255, 255, .06);',
        '--glow: 0 0 22px rgba(139, 139, 255, .45);', '--glass: rgba(12, 10, 36, .70);', '--glass2: rgba(23, 19, 58, .72);',
        "@import '@fontsource/readex-pro/arabic-400.css';", "@import '@fontsource/readex-pro/arabic-500.css';",
        "@import '@fontsource/readex-pro/arabic-600.css';", "@import '@fontsource/readex-pro/arabic-700.css';",
        "@import '@fontsource/readex-pro/latin-400.css';", "@import '@fontsource/readex-pro/latin-500.css';",
        "@import '@fontsource/readex-pro/latin-600.css';", "@import '@fontsource/readex-pro/latin-700.css';",
    ] as $token) {
        expect($css)->toContain($token);
    }

    expect($initializer)
        ->toContain("const storageKey = 'kokshopping-theme';")
        ->toContain('document.startViewTransition')
        ->toContain("window.matchMedia('(prefers-reduced-motion: reduce)')")
        ->toContain("root.classList.toggle('dark', theme === 'dark')");
});
