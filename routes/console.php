<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

if (config('kokshoping.installation') === 'master') {
    Schedule::call(function (): void {
        $today = now(config('app.business_timezone'))->toDateString();
        app(\App\Services\MasterReportingService::class)->dashboard($today, $today, true);
    })->name('master-report-sync')->everyFiveMinutes()->withoutOverlapping(5);

    return;
}

Schedule::call(fn (): int => Artisan::call('background:run'))
    ->name('background-queue')
    ->everyMinute()
    ->withoutOverlapping(2);

Schedule::call(fn (): int => Artisan::call('background:prune'))
    ->name('background-export-prune')
    ->dailyAt('03:00')
    ->withoutOverlapping(10);
