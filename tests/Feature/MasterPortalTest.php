<?php

use App\Http\Middleware\EnsureMasterInstallation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    if (config('kokshoping.installation') !== 'master') {
        config([
            'kokshoping.installation' => 'master',
            'kokshoping.master.database' => config('database.connections.mysql.database'),
            'kokshoping.master.database_user' => config('database.connections.mysql.username'),
            'session.cookie' => 'kokilo_master_session',
            'session.domain' => null,
        ]);
        Route::setRoutes(new RouteCollection);
        Route::middleware('web')->group(base_path('routes/master.php'));
        Route::getRoutes()->refreshNameLookups();
        $this->app['url']->setRoutes(Route::getRoutes());
    }
});

it('accepts a master request only with the explicitly configured independent database identity', function () {
    $response = app(EnsureMasterInstallation::class)->handle(Request::create('/'), fn () => response('master'));

    expect($response->getContent())->toBe('master');
});

it('rejects master database and session redirects before the request reaches the application', function (string $key, mixed $value) {
    config([$key => $value]);

    try {
        app(EnsureMasterInstallation::class)->handle(Request::create('/'), fn () => response('unsafe'));
        $this->fail('The master guard accepted redirected configuration.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(503);
    }
})->with([
    ['database.connections.mysql.database', 'u767871946_kokilo'],
    ['database.connections.mysql.username', 'wrong-user'],
    ['database.connections.mysql.url', 'mysql://other'],
    ['database.connections.mysql.host', '192.0.2.1'],
    ['database.connections.mysql.read', ['host' => '192.0.2.1']],
    ['database.default', 'sqlite'],
    ['session.cookie', 'kokilo_branch2_session'],
    ['session.domain', '.kokilo-sy.com'],
    ['session.connection', 'branch'],
    ['cache.stores.database.lock_connection', 'branch'],
    ['queue.failed.database', 'branch'],
]);

it('allows only an active grand master to sign in and open the central dashboard', function () {
    Role::findOrCreate('Grand Master', 'web');
    $user = User::factory()->create(['is_active' => true, 'password' => Hash::make('Synthetic-Only-2026!')]);
    $user->assignRole('Grand Master');
    $this->get('/dashboard')->assertRedirect('/login');
    $this->get('/login')->assertOk();
    $this->post('/login', ['email' => $user->email, 'password' => 'Synthetic-Only-2026!'])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
    $this->get('/dashboard')->assertOk();
    $this->get('/admin/dashboard')->assertNotFound();
    $this->get('/checkout')->assertNotFound();
    $user->removeRole('Grand Master');
    $this->get('/dashboard')->assertForbidden();
});

it('rejects a branch super administrator and a disabled grand master', function () {
    Role::findOrCreate('Grand Master', 'web');
    Role::findOrCreate('Super Admin', 'web');
    $branchAdmin = User::factory()->create(['is_active' => true, 'password' => Hash::make('Synthetic-Only-2026!')]);
    $branchAdmin->assignRole('Super Admin');
    $disabled = User::factory()->create(['is_active' => false, 'password' => Hash::make('Synthetic-Only-2026!')]);
    $disabled->assignRole('Grand Master');

    foreach ([$branchAdmin, $disabled] as $user) {
        $this->post('/login', ['email' => $user->email, 'password' => 'Synthetic-Only-2026!'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }
});

it('bootstraps one master owner with a strong secret and refuses a second bootstrap', function () {
    $this->artisan('master:bootstrap')
        ->expectsQuestion('الاسم', 'مدير تجريبي')
        ->expectsQuestion('البريد الإلكتروني', 'master-owner@example.test')
        ->expectsQuestion('كلمة المرور', 'Synthetic-Only-2026!')
        ->expectsQuestion('تأكيد كلمة المرور', 'Synthetic-Only-2026!')
        ->assertSuccessful();
    $owner = User::query()->where('email', 'master-owner@example.test')->firstOrFail();
    expect($owner->hasRole('Grand Master'))->toBeTrue()
        ->and(Hash::check('Synthetic-Only-2026!', $owner->password))->toBeTrue();
    $this->artisan('master:bootstrap')->assertFailed();
    expect(User::query()->where('email', 'master-owner@example.test')->count())->toBe(1);
});

it('rejects a weak bootstrap secret without creating an owner', function () {
    $this->artisan('master:bootstrap')
        ->expectsQuestion('الاسم', 'مدير تجريبي')
        ->expectsQuestion('البريد الإلكتروني', 'weak-owner@example.test')
        ->expectsQuestion('كلمة المرور', 'weak')
        ->expectsQuestion('تأكيد كلمة المرور', 'weak')
        ->assertFailed();

    expect(User::query()->where('email', 'weak-owner@example.test')->exists())->toBeFalse();
});
