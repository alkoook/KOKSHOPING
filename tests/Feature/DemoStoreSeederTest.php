<?php

use Database\Seeders\DemoStoreSeeder;

test('demo store seeder refuses to run outside local development', function () {
    expect(fn () => app(DemoStoreSeeder::class)->run())
        ->toThrow(LogicException::class, 'APP_ENV=local');
});
