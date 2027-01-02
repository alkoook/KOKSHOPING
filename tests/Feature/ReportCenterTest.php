<?php

use App\Enums\PaymentMethod;
use App\Jobs\GenerateReportExport;
use App\Livewire\Admin\Reports\Center;
use App\Models\BackgroundTask;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingReportService;
use App\Services\DeliveryManifestPdfService;
use App\Services\FinancialExportWriter;
use App\Services\InvoiceCreationService;
use App\Services\OrderShippingCompanyExportService;
use App\Services\PaymentService;
use App\Services\ReportCenterService;
use App\Services\SalesInvoiceService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\PaymentIntegrationTestContext;
use Tests\Support\ValuedInventoryFixture;

test('all twenty report datasets are reachable and use real empty results', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    $this->actingAs($admin)->get(route('admin.reports.center'))->assertOk()->assertSee('التقارير والتحليلات');

    foreach (array_keys(ReportCenterService::CATALOG) as $slug) {
        $this->actingAs($admin)->get(route('admin.reports.center', ['slug' => $slug]))->assertOk();
    }
    expect(ReportCenterService::CATALOG)->toHaveCount(20);
});

test('report permissions and personal data boundaries are enforced', function () {
    $this->seed(RolePermissionSeeder::class);
    $viewer = User::factory()->create();
    $this->actingAs($viewer)->get(route('admin.reports.center'))->assertForbidden();
    $viewer->givePermissionTo('reports.view');
    $this->actingAs($viewer)->get(route('admin.reports.center', ['slug' => 'sales']))->assertOk();
    $this->actingAs($viewer)->get(route('admin.reports.center', ['slug' => 'customers']))->assertForbidden();
    $this->actingAs($viewer)->get(route('admin.reports.center', ['slug' => 'suppliers']))->assertForbidden();
});

test('report center queues one private filtered export and creates genuine xlsx and pdf files', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    Queue::fake();
    Storage::fake('local');

    Livewire::actingAs($admin)->test(Center::class, ['slug' => 'orders'])
        ->set('search', 'UNMATCHED')
        ->call('requestExport', 'xlsx')
        ->call('requestExport', 'xlsx')
        ->assertHasNoErrors();

    expect(BackgroundTask::query()->count())->toBe(1);
    Queue::assertPushed(GenerateReportExport::class, 1);
    $task = BackgroundTask::query()->firstOrFail();
    expect($task->kind)->toBe('center:orders');
    expect($task->parameters['search'])->toBe('UNMATCHED');
    $writer = app(FinancialExportWriter::class);
    $xlsxPath = $writer->write($task, fn (int $progress) => null);
    expect(Storage::disk('local')->exists($xlsxPath))->toBeTrue();
    $sheet = IOFactory::load(Storage::disk('local')->path($xlsxPath))->getActiveSheet();
    expect((string) $sheet->getCell('A1')->getValue())->toContain('UNMATCHED')->toContain('202');
    expect((string) $sheet->getCell('A2')->getValue())->not->toBe('');

    $task->update(['format' => 'pdf']);
    $pdfPath = $writer->write($task->refresh(), fn (int $progress) => null);
    expect(Storage::disk('local')->get($pdfPath))->toStartWith('%PDF');
});

test('private personal reports remain inaccessible after permission revocation', function () {
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo(['reports.view', 'customers.manage']);
    Storage::fake('local');
    Storage::disk('local')->put('private/background-reports/test.pdf', '%PDF-1.4');
    $task = BackgroundTask::query()->create([
        'user_id' => $user->id,
        'kind' => 'center:customers',
        'format' => 'pdf',
        'status' => 'completed',
        'request_hash' => hash('sha256', 'customer-test-'.$user->id),
        'parameters' => ['from' => '2026-01-01', 'to' => '2026-01-31', 'currency' => 'USD'],
        'progress' => 100,
        'file_path' => 'private/background-reports/test.pdf',
    ]);
    $this->actingAs($user)->get(route('admin.background-tasks.download', $task))->assertOk();
    $user->revokePermissionTo('customers.manage');
    $this->actingAs($user)->get(route('admin.background-tasks.download', $task))->assertForbidden();
});

test('unconfigured official financial report is not queued as a misleading empty export', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    Queue::fake();

    Livewire::actingAs($admin)->test(Center::class, ['slug' => 'profit-loss'])
        ->call('requestExport', 'xlsx')
        ->assertHasErrors('export');
    expect(BackgroundTask::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('large PDF exports include every row in private downloadable parts', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    Storage::fake('local');

    $center = Mockery::mock(ReportCenterService::class);
    $center->shouldReceive('exportSource')->once()->andReturn([
        'columns' => ['number' => 'الرقم'],
        'rows' => (static function (): Generator {
            for ($number = 1; $number <= 401; $number++) {
                yield ['number' => (string) $number];
            }
        })(),
        'basis' => 'USD', 'summary' => ['الصفوف' => '401'], 'comparison' => [],
    ]);
    $task = BackgroundTask::query()->create([
        'user_id' => $admin->id, 'kind' => 'center:orders', 'format' => 'pdf', 'status' => 'completed',
        'request_hash' => hash('sha256', 'large-pdf-'.$admin->id),
        'parameters' => ['from' => '2026-01-01', 'to' => '2026-01-31', 'currency' => 'USD'], 'progress' => 100,
    ]);
    $writer = new FinancialExportWriter(app(AccountingReportService::class), $center, app(DeliveryManifestPdfService::class), app(OrderShippingCompanyExportService::class));
    $path = $writer->write($task, static fn (int $progress) => null);
    expect($path)->toEndWith('.zip');
    $archive = new ZipArchive;
    expect($archive->open(Storage::disk('local')->path($path)))->toBeTrue()
        ->and($archive->numFiles)->toBe(3);
    foreach (range(0, 2) as $index) {
        expect($archive->getFromIndex($index))->toStartWith('%PDF');
    }
    $archive->close();

    $task->update(['file_path' => $path]);
    $this->actingAs($admin)->get(route('admin.background-tasks.download', $task))
        ->assertOk()->assertHeader('content-type', 'application/zip');
});

test('large XLSX exports split complete rows into readable workbooks', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    Storage::fake('local');
    $center = Mockery::mock(ReportCenterService::class);
    $center->shouldReceive('exportSource')->once()->andReturn([
        'columns' => ['number' => 'الرقم'],
        'rows' => (static function (): Generator {
            for ($number = 1; $number <= 5001; $number++) {
                yield ['number' => (string) $number];
            }
        })(),
        'basis' => 'USD', 'summary' => ['الصفوف' => '5001'], 'comparison' => [],
    ]);
    $task = BackgroundTask::query()->create([
        'user_id' => $admin->id, 'kind' => 'center:orders', 'format' => 'xlsx', 'status' => 'completed',
        'request_hash' => hash('sha256', 'large-xlsx-'.$admin->id),
        'parameters' => ['from' => '2026-01-01', 'to' => '2026-01-31', 'currency' => 'USD'], 'progress' => 100,
    ]);
    $writer = new FinancialExportWriter(app(AccountingReportService::class), $center, app(DeliveryManifestPdfService::class), app(OrderShippingCompanyExportService::class));
    $path = $writer->write($task, static fn (int $progress) => null);
    $archive = new ZipArchive;
    expect($path)->toEndWith('.zip')
        ->and($archive->open(Storage::disk('local')->path($path)))->toBeTrue()
        ->and($archive->numFiles)->toBe(2);
    $rowCounts = [];
    foreach (range(0, 1) as $index) {
        $temporary = tempnam(sys_get_temp_dir(), 'kokilo-xlsx-test-');
        file_put_contents($temporary, $archive->getFromIndex($index));
        try {
            $rowCounts[] = IOFactory::load($temporary)->getActiveSheet()->getHighestRow() - 2;
        } finally {
            unlink($temporary);
        }
    }
    $archive->close();
    expect($rowCounts)->toBe([5000, 1]);
});

test('warehouse filtering keeps report rows summaries comparisons and exports aligned', function () {
    $warehouse = Warehouse::factory()->create();
    $other = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '5.0000', 'valuation_quantity' => '5.0000', 'valuation_value' => '25.0000']);
    InventoryLevel::query()->create(['warehouse_id' => $other->id, 'product_variant_id' => $variant->id,
        'quantity' => '8.0000', 'valuation_quantity' => '8.0000', 'valuation_value' => '40.0000']);
    $service = app(ReportCenterService::class);
    $filters = ['warehouse_id' => (string) $warehouse->id];
    $report = $service->report('inventory-valuation', today()->toDateString(), today()->toDateString(), 'USD', '', $filters);
    $export = $service->exportSource('inventory-valuation', today()->toDateString(), today()->toDateString(), 'USD', '', $filters);

    expect($report['rows']->total())->toBe(1)
        ->and($report['summary']['قيمة المخزون'])->toBe('25.0000')
        ->and(collect($export['rows'])->count())->toBe(1)
        ->and($export['summary']['قيمة المخزون'])->toBe($report['summary']['قيمة المخزون']);
});

test('sales collections as of a historical report date exclude later payments', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-10'));
    $actor = User::factory()->create();
    $accounts = PaymentIntegrationTestContext::configure($actor);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['track_inventory' => true]);
    $variant->product->update(['track_inventory' => true]);
    $level = InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '1.0000', 'valuation_quantity' => '1.0000', 'valuation_value' => '10.0000', 'valuation_currency_code' => 'USD']);
    ValuedInventoryFixture::attach($level);
    $invoice = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, '2026-01-10', 'USD',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => '100.0000']], $actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    foreach ([['2026-01-15 12:00:00', '30.0000'], ['2026-02-02 12:00:00', '20.0000']] as [$paidAt, $amount]) {
        $this->travelTo(CarbonImmutable::parse($paidAt));
        app(PaymentService::class)->registerInvoicePayment($invoice, $accounts['usd_cash'], $amount, PaymentMethod::Cash, $actor, $paidAt, (string) Str::uuid());
    }
    $service = app(ReportCenterService::class);
    $report = $service->report('sales', '2026-01-01', '2026-01-31', 'USD');
    $export = $service->exportSource('sales', '2026-01-01', '2026-01-31', 'USD');

    expect(bccomp((string) $report['rows']->items()[0]->paid_total, '30.0000', 4))->toBe(0)
        ->and($report['summary']['مدفوع حتى نهاية الفترة'])->toBe('30.0000')
        ->and(bccomp((string) collect($export['rows'])->first()->paid_total, '30.0000', 4))->toBe(0);
});

test('a current inventory snapshot is not misrepresented as a historical valuation', function () {
    $service = app(ReportCenterService::class);
    $report = $service->report('inventory-valuation', '2020-01-01', '2020-01-31', 'USD');

    expect($report['rows']->total())->toBe(0)
        ->and($report['warning'])->toContain('لا توجد لقطة تقييم تاريخية');
    expect(fn () => $service->exportSource('inventory-valuation', '2020-01-01', '2020-01-31', 'USD'))
        ->toThrow(DomainException::class);
});
