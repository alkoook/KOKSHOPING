<?php

use App\Enums\AccountType;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FinancialPeriodStatus;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingConfiguration;
use App\Models\FinancialPeriod;
use App\Models\User;
use App\Services\BranchReportingSnapshotService;
use App\Services\MasterReportingService;
use App\Services\AccountingConfigurationService;
use App\Services\AccountingPostingService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

function reportFixture(string $branch, string $currency = 'USD'): array
{
    return [
        'installation' => $branch, 'from' => '2027-01-02', 'to' => '2027-01-02',
        'generated_at' => now()->toIso8601String(), 'functional_currency' => $currency,
        'sales' => [['currency' => $currency, 'denomination' => null, 'documents' => 1, 'amount' => '20.0000']],
        'revenue' => '20.0000', 'cogs' => '8.0000', 'gross_profit' => '12.0000',
        'expenses' => '2.0000', 'net_profit' => '10.0000',
        'treasury' => [$currency => '15.0000'], 'receivables' => [$currency => '5.0000'],
        'payables' => [$currency => '3.0000'], 'orders' => ['delivered' => 1],
        'inventory' => ['quantity' => '7.0000', 'reserved' => '1.0000', 'value' => '14.0000', 'currency' => $currency],
        'warnings' => [],
    ];
}

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'kokshoping.reporting.branches.branch1.url' => 'http://127.0.0.1:18081',
        'kokshoping.reporting.branches.branch2.url' => 'http://127.0.0.1:18082',
        'kokshoping.reporting.branches.branch1.token' => str_repeat('a', 40),
        'kokshoping.reporting.branches.branch2.token' => str_repeat('b', 40),
    ]);
    Cache::flush();
});

test('branch reporting refuses missing and incorrect credentials before reading accounting', function (): void {
    config(['kokshoping.installation' => 'branch1', 'kokshoping.reporting.inbound_token' => str_repeat('a', 40)]);
    $report = Mockery::mock(BranchReportingSnapshotService::class);
    $report->shouldNotReceive('snapshot');
    app()->instance(BranchReportingSnapshotService::class, $report);

    $this->getJson('/internal/master-report?from=2027-01-02&to=2027-01-02')->assertNotFound();
    $this->withToken(str_repeat('b', 40))->getJson('/internal/master-report?from=2027-01-02&to=2027-01-02')->assertNotFound();
});

test('branch reporting returns authorized aggregate data without personal information', function (): void {
    config(['kokshoping.installation' => 'branch1', 'kokshoping.reporting.inbound_token' => str_repeat('a', 40)]);
    $report = Mockery::mock(BranchReportingSnapshotService::class);
    $report->shouldReceive('snapshot')->once()->with('2027-01-02', '2027-01-02')->andReturn(reportFixture('branch1'));
    app()->instance(BranchReportingSnapshotService::class, $report);

    $this->withToken(str_repeat('a', 40))->getJson('/internal/master-report?from=2027-01-02&to=2027-01-02')
        ->assertOk()->assertJsonPath('revenue', '20.0000')->assertDontSee('customer_name');
});

test('branch accounting source marks missing COGS mapping unavailable rather than zero', function (): void {
    config(['kokshoping.installation' => 'branch1']);
    AccountingConfiguration::query()->create(['singleton_key' => 1, 'functional_currency_code' => 'USD']);
    $snapshot = app(BranchReportingSnapshotService::class)->snapshot('2027-01-02', '2027-01-02');

    expect($snapshot['revenue'])->toBe('0.0000')
        ->and($snapshot['cogs'])->toBeNull()
        ->and($snapshot['gross_profit'])->toBeNull()
        ->and($snapshot['warnings'])->not->toBeEmpty();
});

test('branch accounting source reconciles posted revenue, FIFO cost account and gross profit', function (): void {
    config(['kokshoping.installation' => 'branch1']);
    $actor = User::factory()->create();
    Permission::findOrCreate('accounting.configuration.manage', 'web');
    Permission::findOrCreate('accounting.accounts.manage', 'web');
    $actor->givePermissionTo(['accounting.configuration.manage', 'accounting.accounts.manage']);
    app(AccountingConfigurationService::class)->setFunctionalCurrency('USD', $actor);
    app(AccountingConfigurationService::class)->activate($actor);
    FinancialPeriod::query()->create(['name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31', 'status' => FinancialPeriodStatus::Open]);
    $make = static fn (string $code, AccountType $type, NormalBalance $normal): Account => Account::query()->create([
        'code' => $code, 'name' => 'حساب اصطناعي '.$code, 'type' => $type, 'normal_balance' => $normal,
        'is_active' => true, 'allows_posting' => true,
    ]);
    $cash = $make('MAST-110', AccountType::Asset, NormalBalance::Debit);
    $stock = $make('MAST-120', AccountType::Asset, NormalBalance::Debit);
    $revenue = $make('MAST-410', AccountType::Revenue, NormalBalance::Credit);
    $cost = $make('MAST-510', AccountType::Expense, NormalBalance::Debit);
    AccountingAccountMapping::query()->create(['purpose' => FinancialAccountPurpose::CostOfGoodsSold, 'account_id' => $cost->id, 'configured_by' => $actor->id]);
    $posting = app(AccountingPostingService::class);
    $posting->post($actor, 'test.master.revenue', '2027-01-02', 'مبيعات اصطناعية', [
        ['account_id' => $cash->id, 'debit' => '20.0000'],
        ['account_id' => $revenue->id, 'credit' => '20.0000'],
    ], $actor, (string) Str::uuid());
    $posting->post($actor, 'test.master.cogs', '2027-01-02', 'تكلفة اصطناعية', [
        ['account_id' => $cost->id, 'debit' => '8.0000'],
        ['account_id' => $stock->id, 'credit' => '8.0000'],
    ], $actor, (string) Str::uuid());

    $snapshot = app(BranchReportingSnapshotService::class)->snapshot('2027-01-02', '2027-01-02');

    expect($snapshot['revenue'])->toBe('20.0000')
        ->and($snapshot['cogs'])->toBe('8.0000')
        ->and($snapshot['gross_profit'])->toBe('12.0000')
        ->and($snapshot['expenses'])->toBe('0.0000')
        ->and($snapshot['net_profit'])->toBe('12.0000');
});

test('master combines compatible currencies and keeps a separate total for each denomination', function (): void {
    $first = reportFixture('branch1');
    $second = reportFixture('branch2');
    $first['sales'][] = ['currency' => 'SYP', 'denomination' => 'old', 'documents' => 1, 'amount' => '100.0000'];
    $second['sales'][] = ['currency' => 'SYP', 'denomination' => 'new', 'documents' => 1, 'amount' => '1.0000'];
    Http::fake([
        '127.0.0.1:18081/*' => Http::response($first),
        '127.0.0.1:18082/*' => Http::response($second),
    ]);
    $report = app(MasterReportingService::class)->dashboard('2027-01-02', '2027-01-02');

    expect($report['totals']['revenue'])->toBe('40.0000')
        ->and($report['totals']['cogs'])->toBe('16.0000')
        ->and($report['totals']['treasury']['USD'])->toBe('30.0000')
        ->and($report['totals']['sales'])->toHaveCount(3);
    Http::assertSentCount(2);
    app(MasterReportingService::class)->dashboard('2027-01-02', '2027-01-02');
    Http::assertSentCount(2);
});

test('master never combines different functional currencies', function (): void {
    Http::fake([
        '127.0.0.1:18081/*' => Http::response(reportFixture('branch1', 'USD')),
        '127.0.0.1:18082/*' => Http::response(reportFixture('branch2', 'SYP')),
    ]);
    $report = app(MasterReportingService::class)->dashboard('2027-01-02', '2027-01-02');

    expect($report['totals']['revenue'])->toBeNull()
        ->and($report['totals']['net_profit'])->toBeNull()
        ->and($report['totals']['treasury'])->toHaveKeys(['USD', 'SYP']);
});

test('master refuses malformed financial payloads instead of publishing a total', function (): void {
    $invalid = reportFixture('branch1');
    $invalid['treasury']['USD'] = 'not-a-balance';
    Http::fake([
        '127.0.0.1:18081/*' => Http::response($invalid),
        '127.0.0.1:18082/*' => Http::response(reportFixture('branch2')),
    ]);

    $report = app(MasterReportingService::class)->dashboard('2027-01-02', '2027-01-02');

    expect($report['branches']['branch1']['state'])->toBe('offline')
        ->and($report['totals'])->toBeNull();
});

test('master rejects mismatched branch identity and keeps stale data labelled', function (): void {
    $phase = 1;
    Http::fake(function ($request) use (&$phase) {
        if ($phase === 3) {
            return Http::response([], 503);
        }

        return Http::response(reportFixture($phase === 1 ? 'branch2' : (str_contains($request->url(), ':18081') ? 'branch1' : 'branch2')));
    });
    $service = app(MasterReportingService::class);
    $first = $service->dashboard('2027-01-02', '2027-01-02');
    expect($first['branches']['branch1']['state'])->toBe('offline')->and($first['totals'])->toBeNull();

    $phase = 2;
    expect($service->dashboard('2027-01-02', '2027-01-02', true)['branches']['branch1']['state'])->toBe('online');
    $phase = 3;
    $stale = $service->dashboard('2027-01-02', '2027-01-02', true);
    expect($stale['branches']['branch1']['state'])->toBe('stale')->and($stale['totals'])->toBeNull();
});
