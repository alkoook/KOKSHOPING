<?php

test('the storefront is public while admin remains protected', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('KOKILO');

    $this->get(route('admin.dashboard'))
        ->assertRedirect(route('login'));
});
