<?php

use App\Livewire\Auth\Login;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
});

test('the login screen renders for guests', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee(config('app.name'));
});

test('an active administrator can sign in', function () {
    $user = User::factory()->create([
        'email' => 'admin@example.test',
        'password' => Hash::make('secret-password'),
        'is_active' => true,
    ]);
    $user->assignRole('Admin');

    Livewire::test(Login::class)
        ->set('email', $user->email)
        ->set('password', 'secret-password')
        ->call('login')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.dashboard'));

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->last_login_at)->not->toBeNull();
});

test('a user without permission cannot open a protected module', function () {
    $user = User::factory()->create(['is_active' => true]);

    $this->actingAs($user)
        ->get(route('admin.products.index'))
        ->assertForbidden();
});

test('an inactive authenticated user is logged out', function () {
    $user = User::factory()->create(['is_active' => false]);

    $this->actingAs($user)
        ->get(route('admin.dashboard'))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});
