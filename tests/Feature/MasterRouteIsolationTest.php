<?php

use App\Http\Middleware\SetApplicationLocale;
use App\Models\User;
use App\Services\StorefrontSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

it('registers no branch routes or branch scheduled jobs for the master identity', function () {
    $env = ['APP_ENV' => 'testing', 'KOKILO_INSTALLATION' => 'master', 'DB_URL' => ''];
    $routes = new Process([PHP_BINARY, 'artisan', 'route:list', '--json', '--no-interaction'], base_path(), $env);
    $routes->mustRun();
    $registered = json_decode($routes->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    expect(collect($registered)->pluck('uri')->all())
        ->not->toContain('admin/dashboard', 'products/{product:slug}', 'checkout');

    $schedule = new Process([PHP_BINARY, 'artisan', 'schedule:list', '--no-interaction'], base_path(), $env);
    $schedule->mustRun();
    expect($schedule->getOutput())->not->toContain('background-queue', 'background-export-prune');
});

it('retains the branch administration and storefront routes for branch two', function () {
    $routes = new Process([PHP_BINARY, 'artisan', 'route:list', '--json', '--no-interaction'], base_path(), [
        'APP_ENV' => 'testing',
        'KOKILO_INSTALLATION' => 'branch2',
        'DB_URL' => '',
    ]);
    $routes->mustRun();
    $registered = json_decode($routes->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    expect(collect($registered)->pluck('uri')->all())->toContain('admin/dashboard', 'checkout');
});

it('refuses to register routes or scheduled jobs for an unknown installation identity', function (string $command) {
    $process = new Process([PHP_BINARY, 'artisan', $command, '--no-interaction'], base_path(), [
        'APP_ENV' => 'testing',
        'KOKILO_INSTALLATION' => 'unexpected',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => ':memory:',
        'DB_URL' => '',
    ]);
    $process->run();

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getOutput().$process->getErrorOutput())->toContain('Unknown installation identity');
})->with(['route:list', 'schedule:list']);

it('fails closed if a routes cache could contain branch routes', function () {
    $cache = tempnam(storage_path('framework'), 'kokilo-master-routes-');

    try {
        $routes = new Process([PHP_BINARY, 'artisan', 'route:list', '--json', '--no-interaction'], base_path(), [
            'APP_ENV' => 'testing',
            'KOKILO_INSTALLATION' => 'master',
            'APP_ROUTES_CACHE' => 'storage/framework/'.basename($cache),
            'DB_URL' => '',
        ]);
        $routes->run();

        expect($routes->isSuccessful())->toBeFalse();
        expect($routes->getOutput().$routes->getErrorOutput())->toContain('Cached routes are not supported');
    } finally {
        unlink($cache);
    }
});

it('does not consult branch storefront settings for the master locale', function () {
    config(['kokshoping.installation' => 'master']);
    $this->app->bind(StorefrontSettings::class, fn () => throw new RuntimeException('Unexpected branch settings access.'));

    $response = app(SetApplicationLocale::class)->handle(Request::create('/'), fn () => response('ok'));

    expect($response->getContent())->toBe('ok');
    expect(app()->getLocale())->toBe('ar');
});

it('does not grant master access from the branch super administrator bypass', function () {
    config(['kokshoping.installation' => 'master']);
    $user = User::factory()->create();
    Role::findOrCreate('Super Admin', 'web');
    $user->assignRole('Super Admin');
    Gate::define('master.dashboard.view', fn (User $user): bool => false);

    expect(Gate::forUser($user)->allows('master.dashboard.view'))->toBeFalse();
});

it('preserves the branch super administrator permission behavior', function () {
    config(['kokshoping.installation' => 'branch1']);
    $user = User::factory()->create();
    Role::findOrCreate('Super Admin', 'web');
    $user->assignRole('Super Admin');
    Gate::define('branch.test', fn (User $user): bool => false);

    expect(Gate::forUser($user)->allows('branch.test'))->toBeTrue();
});

it('rejects a branch configuration cache when the trusted entry point expects master', function () {
    $cache = tempnam(storage_path('framework'), 'kokilo-master-config-');
    $cachePath = 'storage/framework/'.basename($cache);
    $environment = [
        'APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => $cachePath,
        'KOKILO_INSTALLATION' => 'branch1', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '',
    ];

    try {
        unlink($cache);
        (new Process([PHP_BINARY, 'artisan', 'config:cache', '--no-interaction'], base_path(), $environment))->mustRun();
        $environment['KOKILO_INSTALLATION'] = 'master';
        $code = 'define("KOKILO_EXPECTED_INSTALLATION", "master"); $_SERVER["argv"] = ["artisan", "route:list", "--json"]; require "artisan";';
        $routes = new Process([PHP_BINARY, '-r', $code], base_path(), $environment);
        $routes->run();

        expect($routes->isSuccessful())->toBeFalse()
            ->and($routes->getOutput().$routes->getErrorOutput())->toContain('Installation identity does not match the trusted entry point');
    } finally {
        if (is_file($cache)) {
            unlink($cache);
        }
    }
});
