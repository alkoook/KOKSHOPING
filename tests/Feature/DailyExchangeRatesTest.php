<?php

use App\Enums\ExchangeRateType;
use App\Enums\SypDenomination;
use App\Livewire\Admin\Accounting\DailyExchangeRates;
use App\Models\User;
use App\Services\DailyExchangeRateService;
use App\Services\ExchangeRateService;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;

test('daily rate uses historical fallback but never a future rate', function () {
    $this->seed(RolePermissionSeeder::class);
    $actor = User::factory()->create();
    $actor->givePermissionTo('accounting.exchange-rates.manage');
    $service = app(DailyExchangeRateService::class);
    expect($service->effectiveFor('2026-04-30'))->toBeNull();

    expect(fn () => $service->record('2026-05-01', '12000', SypDenomination::Old, 'مصدر موثق', $actor))->toThrow(DomainException::class);
    $rates = app(ExchangeRateService::class);
    $pair = [
        'usd_to_syp' => $rates->record('USD', 'SYP', '120.000000000000', ExchangeRateType::Accounting, '2026-05-01', 'Historical normalized fixture', $actor, 'SYP_OLD:12000'),
        'syp_to_usd' => $rates->record('SYP', 'USD', '0.008333333333', ExchangeRateType::Accounting, '2026-05-01', 'Historical normalized fixture', $actor, 'SYP_OLD:12000'),
    ];

    expect($pair['usd_to_syp']->rate)->toBe('120.000000000000')
        ->and($pair['syp_to_usd']->rate)->toBe('0.008333333333')
        ->and($service->effectiveFor('2026-05-03')?->id)->toBe($pair['usd_to_syp']->id)
        ->and($service->effectiveFor('2026-04-30'))->toBeNull();
});

test('same-day correction needs authorization and preserves the original row', function () {
    $this->seed(RolePermissionSeeder::class);
    $actor = User::factory()->create();
    $actor->givePermissionTo('accounting.exchange-rates.manage');
    $service = app(DailyExchangeRateService::class);
    $first = $service->record('2026-05-01', '100', SypDenomination::New, 'الأول', $actor);

    expect(fn () => $service->record('2026-05-01', '110', SypDenomination::New, 'الثاني', $actor))->toThrow(DomainException::class);
    expect(fn () => $service->record('2026-05-01', '110', SypDenomination::New, 'الثاني', $actor, 'تصحيح موثق'))->toThrow(DomainException::class);

    $actor->givePermissionTo('accounting.exchange-rates.override');
    $second = $service->record('2026-05-01', '110', SypDenomination::New, 'الثاني', $actor, 'تصحيح موثق');
    expect($first['usd_to_syp']->fresh()->rate)->toBe('100.000000000000')
        ->and($second['usd_to_syp']->supersedes_exchange_rate_id)->toBe($first['usd_to_syp']->id)
        ->and($service->effectiveFor('2026-05-01')?->id)->toBe($second['usd_to_syp']->id);
});

test('daily exchange rate page is permission guarded', function () {
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('admin.accounting.exchange-rates'))->assertForbidden();
    $user->givePermissionTo('accounting.exchange-rates.manage');
    Livewire::actingAs($user)->test(DailyExchangeRates::class)->assertOk();
});
