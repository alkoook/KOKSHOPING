<?php

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\FinancialAccountPurpose;
use App\Enums\NormalBalance;
use App\Livewire\Admin\Accounting\Configuration;
use App\Livewire\Admin\Treasury\Index as TreasuryIndex;
use App\Models\Account;
use App\Models\AccountingConfiguration;
use App\Models\User;
use App\Services\AccountingAccountMappingService;
use App\Services\StandardChartSetupService;
use Database\Seeders\ReferenceDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use DomainException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

test('standard merchant chart provisioning is idempotent and creates no balances or activation', function () {
    $this->seed([RolePermissionSeeder::class, ReferenceDataSeeder::class]);
    $admin = User::factory()->create();
    $admin->assignRole('Super Admin');
    $setup = app(StandardChartSetupService::class);

    $first = $setup->provision($admin);
    $second = $setup->provision($admin);
    $purposeCount = count(ControlAccountPurpose::cases()) + count(FinancialAccountPurpose::cases()) + 1;

    expect($first['created'])->toBe($purposeCount)
        ->and($second['created'])->toBe(0)
        ->and($second['existing'])->toBe($purposeCount)
        ->and(Account::query()->count())->toBe($purposeCount)
        ->and(collect(app(AccountingAccountMappingService::class)->overview())->every(fn (array $row): bool => $row['status'] === 'valid'))->toBeTrue()
        ->and(Account::query()->where('name', 'رأس المال')->where('type', AccountType::Equity)->count())->toBe(1)
        ->and(DB::table('journal_entries')->count())->toBe(0)
        ->and(DB::table('treasury_movements')->count())->toBe(0)
        ->and(AccountingConfiguration::query()->whereNotNull('activated_at')->exists())->toBeFalse();

    $capital = Account::query()->where('name', 'رأس المال')->firstOrFail();
    Livewire::actingAs($admin)->test(TreasuryIndex::class)->call('prepareCapitalContribution')
        ->assertSet('movementType', 'deposit')
        ->assertSet('offsetAccountId', (string) $capital->id)
        ->assertHasNoErrors();
    expect(DB::table('treasury_movements')->count())->toBe(0);
});

test('standard chart setup is denied to users without accounting configuration permission', function () {
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->assignRole('Sales');

    Livewire::actingAs($user)->test(Configuration::class)->assertForbidden();
    expect(Account::query()->count())->toBe(0);
});

test('standard chart setup preserves a conflicting existing account without partial mappings', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Super Admin');
    $code = 'KOK-C-'.mb_strtoupper(substr(hash('sha256', ControlAccountPurpose::Receivables->value), 0, 8));
    Account::query()->create([
        'code' => $code, 'name' => 'حساب تاريخي مختلف', 'type' => AccountType::Asset,
        'normal_balance' => NormalBalance::Debit, 'is_active' => true,
        'is_control_account' => true, 'allows_posting' => false,
    ]);

    expect(fn () => app(StandardChartSetupService::class)->provision($admin))->toThrow(DomainException::class);
    expect(Account::query()->count())->toBe(1)
        ->and(DB::table('accounting_control_accounts')->count())->toBe(0)
        ->and(DB::table('accounting_account_mappings')->count())->toBe(0);
});

test('duplicate accounting account codes show an Arabic validation message', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Super Admin');
    Account::query()->create([
        'code' => 'DUP-1', 'name' => 'حساب قائم', 'type' => AccountType::Asset,
        'normal_balance' => NormalBalance::Debit, 'is_active' => true,
        'is_control_account' => false, 'allows_posting' => true,
    ]);
    app()->setLocale('ar');

    Livewire::actingAs($admin)->test(Configuration::class)
        ->set('newAccountCode', 'DUP-1')
        ->set('newAccountName', 'حساب جديد')
        ->call('createAccount')
        ->assertHasErrors(['newAccountCode' => 'unique'])
        ->assertSee('رمز الحساب المحاسبي مستخدم مسبقاً.');

    expect(Account::query()->count())->toBe(1);
});
