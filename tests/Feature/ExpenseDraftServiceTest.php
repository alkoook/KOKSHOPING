<?php

use App\Enums\DocumentStatus;
use App\Enums\PaymentMethod;
use App\Livewire\Admin\Expenses\Index as ExpensesIndex;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Services\ExpenseDraftService;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

test('expense entry is an idempotent unposted draft without a fictitious cash or journal movement', function () {
    $actor = User::factory()->create();
    Permission::findOrCreate('expenses.manage', 'web');
    $actor->givePermissionTo('expenses.manage');
    $category = ExpenseCategory::factory()->create();
    $data = [
        'category_id' => $category->id,
        'expense_date' => today()->toDateString(),
        'currency' => 'USD',
        'amount' => '25.0000',
        'payment_method' => PaymentMethod::Cash,
        'description' => 'مصروف اختباري',
        'notes' => null,
    ];
    $key = (string) Str::uuid();

    $draft = app(ExpenseDraftService::class)->create($data, [], $actor, $key);
    $replayed = app(ExpenseDraftService::class)->create($data, [], $actor, $key);

    expect($draft->status)->toBe(DocumentStatus::Draft)
        ->and($replayed->is($draft))->toBeTrue()
        ->and(Expense::query()->count())->toBe(1)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and(TreasuryMovement::query()->count())->toBe(0);
});

test('expense draft rejects unauthorized creation and a reused key with different values', function () {
    $actor = User::factory()->create();
    $category = ExpenseCategory::factory()->create();
    $data = [
        'category_id' => $category->id,
        'expense_date' => today()->toDateString(),
        'currency' => 'USD',
        'amount' => '25.0000',
        'payment_method' => PaymentMethod::Cash,
        'description' => 'مصروف اختباري',
        'notes' => null,
    ];
    $service = app(ExpenseDraftService::class);

    expect(fn () => $service->create($data, [], $actor, (string) Str::uuid()))
        ->toThrow(DomainException::class, 'لا تملك صلاحية');

    Permission::findOrCreate('expenses.manage', 'web');
    $actor->givePermissionTo('expenses.manage');
    $key = (string) Str::uuid();
    $service->create($data, [], $actor, $key);

    expect(fn () => $service->create([...$data, 'amount' => '26.0000'], [], $actor, $key))
        ->toThrow(DomainException::class, 'لبيانات مختلفة');
    expect(Expense::query()->count())->toBe(1);
});

test('the admin expense form clearly saves a draft rather than reporting a fictional payment', function () {
    $actor = User::factory()->create();
    Permission::findOrCreate('expenses.manage', 'web');
    $actor->givePermissionTo('expenses.manage');
    $category = ExpenseCategory::factory()->create();

    Livewire::actingAs($actor)->test(ExpensesIndex::class)
        ->set('categoryId', $category->id)
        ->set('currency', 'USD')
        ->set('amount', '25.0000')
        ->set('paymentMethod', PaymentMethod::Cash->value)
        ->set('description', 'مصروف اختباري')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('مسودة غير مرحّلة');

    expect(Expense::query()->sole()->status)->toBe(DocumentStatus::Draft)
        ->and(TreasuryMovement::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});

test('credit expense drafts require a supplier and preserve that party on idempotent retry', function () {
    $actor = User::factory()->create();
    Permission::findOrCreate('expenses.manage', 'web');
    $actor->givePermissionTo('expenses.manage');
    $category = ExpenseCategory::factory()->create();
    $supplier = Supplier::factory()->create();
    $data = [
        'category_id' => $category->id,
        'expense_date' => today()->toDateString(),
        'currency' => 'USD',
        'amount' => '25.0000',
        'payment_method' => PaymentMethod::Credit,
        'description' => 'مصروف آجل اختباري',
        'notes' => null,
    ];
    $service = app(ExpenseDraftService::class);
    expect(fn () => $service->create($data, [], $actor, (string) Str::uuid()))->toThrow(DomainException::class);

    $data['supplier_id'] = $supplier->id;
    $key = (string) Str::uuid();
    $first = $service->create($data, [], $actor, $key);
    $replay = $service->create($data, [], $actor, $key);
    expect($first->supplier_id)->toBe($supplier->id)
        ->and($replay->id)->toBe($first->id)
        ->and($first->status)->toBe(DocumentStatus::Draft);
});
