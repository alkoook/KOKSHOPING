<?php

use App\Jobs\GenerateReportExport;
use App\Livewire\Admin\BackgroundTasks\Index;
use App\Models\BackgroundTask;
use App\Models\User;
use App\Services\FinancialExportWriter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;

test('only report-authorized users can create background exports', function () {
    Queue::fake();
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('admin.background-tasks.index'))->assertForbidden();

    $this->seed(RolePermissionSeeder::class);
    $user->givePermissionTo('reports.view');
    Livewire::actingAs($user)->test(Index::class)
        ->call('requestExport')
        ->assertHasNoErrors();

    expect(BackgroundTask::query()->count())->toBe(1);
    Queue::assertPushed(GenerateReportExport::class, 1);
});

test('duplicate report requests dispatch only one job', function () {
    Queue::fake();
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo('reports.view');
    $component = Livewire::actingAs($user)->test(Index::class);
    $component->call('requestExport')->call('requestExport');

    expect(BackgroundTask::query()->count())->toBe(1);
    Queue::assertPushed(GenerateReportExport::class, 1);
});

test('completed report downloads are private to the requester', function () {
    $this->seed(RolePermissionSeeder::class);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $owner->givePermissionTo('reports.view');
    $other->givePermissionTo('reports.view');
    Storage::fake('local');
    Storage::disk('local')->put('private/background-reports/1.xlsx', 'test');
    $task = BackgroundTask::query()->create([
        'user_id' => $owner->id, 'kind' => 'sales', 'format' => 'xlsx', 'status' => 'completed',
        'request_hash' => hash('sha256', 'test'), 'parameters' => ['from' => '2026-01-01', 'to' => '2026-01-31', 'currency' => 'USD'],
        'progress' => 100, 'file_path' => 'private/background-reports/1.xlsx',
    ]);

    $this->actingAs($other)->get(route('admin.background-tasks.download', $task))->assertForbidden();
    $this->actingAs($owner)->get(route('admin.background-tasks.download', $task))->assertOk();
});

test('sales export job writes a private XLSX file and completes', function () {
    Storage::fake('local');
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo('reports.view');
    $task = BackgroundTask::query()->create([
        'user_id' => $user->id, 'kind' => 'sales', 'status' => 'pending',
        'request_hash' => hash('sha256', 'export'),
        'parameters' => ['from' => '2026-01-01', 'to' => '2026-01-31', 'currency' => 'USD'],
    ]);

    (new GenerateReportExport($task->id))->handle(app(FinancialExportWriter::class));

    expect($task->fresh()->status)->toBe('completed')
        ->and($task->fresh()->progress)->toBe(100);
    Storage::disk('local')->assertExists($task->fresh()->file_path);
    expect(substr(Storage::disk('local')->get($task->fresh()->file_path), 0, 2))->toBe('PK');
    $sheet = IOFactory::load(Storage::disk('local')->path($task->fresh()->file_path));
    expect($sheet->getActiveSheet()->getCell('A1')->getValue())->toContain('2026-01-01 — 2026-01-31')
        ->and($sheet->getActiveSheet()->getCell('A2')->getValue())->toBe('رقم الفاتورة');
    $sheet->disconnectWorksheets();
});

test('financial report job writes a downloadable PDF', function () {
    Storage::fake('local');
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo('reports.view');
    $task = BackgroundTask::query()->create([
        'user_id' => $user->id, 'kind' => 'trial_balance', 'format' => 'pdf', 'status' => 'pending',
        'request_hash' => hash('sha256', 'pdf'),
        'parameters' => ['from' => '2026-01-01', 'to' => '2026-01-31', 'currency' => 'USD'],
    ]);

    (new GenerateReportExport($task->id))->handle(app(FinancialExportWriter::class));

    expect($task->fresh()->status)->toBe('completed')
        ->and(substr(Storage::disk('local')->get($task->fresh()->file_path), 0, 4))->toBe('%PDF');
});

test('expired export files are pruned without removing task history', function () {
    Storage::fake('local');
    $user = User::factory()->create();
    Storage::disk('local')->put('private/background-reports/old.xlsx', 'old');
    $task = BackgroundTask::query()->create([
        'user_id' => $user->id, 'kind' => 'sales', 'status' => 'completed', 'format' => 'xlsx',
        'request_hash' => hash('sha256', 'old'),
        'parameters' => ['from' => '2026-01-01', 'to' => '2026-01-31', 'currency' => 'USD'],
        'file_path' => 'private/background-reports/old.xlsx', 'finished_at' => now()->subDays(31),
    ]);

    $this->artisan('background:prune')->assertSuccessful();

    Storage::disk('local')->assertMissing('private/background-reports/old.xlsx');
    expect($task->fresh())->not->toBeNull()->and($task->fresh()->file_path)->toBeNull();
});
