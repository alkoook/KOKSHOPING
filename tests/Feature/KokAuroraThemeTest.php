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
        ->assertSee('store-theme-menu', false)
        ->assertSee('role="menuitemradio"', false)
        ->assertSee('حسب الجهاز')
        ->assertSee('فاتح')
        ->assertSee('داكن');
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

        $this->actingAs($user)
            ->get(route('storefront.home'))
            ->assertOk()
            ->assertSee("const serverDefault = '".$theme."';", false)
            ->assertSee('class="storefront-body"', false);
    }
});
