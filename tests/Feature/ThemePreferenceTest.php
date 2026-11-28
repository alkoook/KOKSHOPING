<?php

use App\Livewire\Admin\Settings\Index;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

test('saving a user theme preference also queues local browser synchronization', function () {
    $user = User::factory()->create(['theme' => 'system']);
    Gate::define('settings.manage', fn (User $candidate): bool => $candidate->is($user));

    Livewire::actingAs($user)->test(Index::class)
        ->set('preferredTheme', 'dark')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSessionHas('theme_mode', 'dark');

    expect($user->fresh()->theme)->toBe('dark');
});
