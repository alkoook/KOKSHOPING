<?php

use App\Jobs\GenerateDailyBusinessSummary;
use App\Livewire\Admin\Dashboard;
use App\Models\AccountingConfiguration;
use App\Models\DailyBusinessSummary;
use App\Models\User;
use App\Services\DailyBusinessSummaryService;
use App\Services\TelegramService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    AccountingConfiguration::query()->create(['singleton_key' => 1, 'functional_currency_code' => 'USD']);
});

test('dashboard summary submission is permission guarded', function (): void {
    $user = User::factory()->create();
    $user->givePermissionTo('dashboard.view');

    Livewire::actingAs($user)->test(Dashboard::class)->call('previewEndOfDay')->assertForbidden();
    Livewire::actingAs($user)->test(Dashboard::class)->call('queueEndOfDay')->assertForbidden();
});

test('summary preview separates original totals and functional profit without inventing a rate', function (): void {
    $data = app(DailyBusinessSummaryService::class)->snapshot('2026-06-01');

    expect($data['rate'])->toBeNull()
        ->and($data['sales'])->toBe([])
        ->and($data['net_profit'])->toBe('0.0000')
        ->and($data['delivery']['awaiting_receipt'])->toBe(0)
        ->and($data['delivery']['quarantined'])->toBe(0)
        ->and($data['delivery']['discrepancies_open'])->toBe(0)
        ->and(app(DailyBusinessSummaryService::class)->message($data))->toContain('فروقات التحصيل المفتوحة للمراجعة')
        ->and($data['warnings'])->toContain('لا يوجد سعر USD/SYP معتمد لهذا اليوم أو قبله.');
});

test('confirmed summary is queued once and a retryable job stores its delivery status', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $user->givePermissionTo(['dashboard.view', 'reports.daily-summary.send']);
    $telegram = Mockery::mock(TelegramService::class);
    $telegram->shouldReceive('enabledFor')->with('administrative')->andReturn(true);
    $telegram->shouldReceive('send')->once();
    app()->instance(TelegramService::class, $telegram);

    $component = Livewire::actingAs($user)->test(Dashboard::class)
        ->set('summaryDate', '2026-06-01')
        ->call('previewEndOfDay')
        ->call('queueEndOfDay')
        ->assertHasNoErrors();

    $component->call('queueEndOfDay');
    expect(DailyBusinessSummary::query()->count())->toBe(1);
    Queue::assertPushed(GenerateDailyBusinessSummary::class, 1);

    $summary = DailyBusinessSummary::query()->firstOrFail();
    (new GenerateDailyBusinessSummary($summary->id))->handle(app(DailyBusinessSummaryService::class), $telegram);
    expect($summary->fresh()->status)->toBe('sent')
        ->and($summary->fresh()->snapshot['functional_currency'])->toBe('USD')
        ->and($summary->fresh()->delivered_parts)->toBe(1);
});
