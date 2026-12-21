<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Livewire\Admin\Orders\Index;
use App\Models\BackgroundTask;
use App\Models\Order;
use App\Models\User;
use App\Services\FinancialExportWriter;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;

test('shipping company workbook preserves template and exports exact outstanding merchandise without customer records in reusable template', function () {
    Storage::fake('local');
    $first = Order::factory()->create([
        'status' => OrderStatus::Confirmed,
        'customer_name' => 'عمر سالم خالد', 'customer_phone' => '0933123456',
        'shipping_city' => 'دمشق', 'shipping_area' => 'المزة', 'shipping_address' => 'شارع النور بناء 5',
        'notes' => 'يرجى الاتصال قبل الوصول', 'currency' => 'SYP',
        'subtotal' => '2500.0000', 'discount_total' => '500.0000',
        'shipping_total' => '0.0000', 'grand_total' => '2000.0000',
    ]);
    $second = Order::factory()->create([
        'status' => OrderStatus::Shipped,
        'customer_name' => 'ليلى أحمد حسن', 'customer_phone' => '+963944123456',
        'shipping_city' => 'حلب', 'shipping_area' => 'الجميلية', 'shipping_address' => 'البناء 12 الطابق 2',
        'currency' => 'USD', 'subtotal' => '25.0000', 'shipping_total' => '3.0000', 'grand_total' => '28.0000',
    ]);
    $user = User::factory()->create();
    $task = BackgroundTask::query()->create([
        'user_id' => $user->id, 'kind' => 'shipping_company_import', 'format' => 'xlsx',
        'request_hash' => hash('sha256', 'shipping-company-template'), 'status' => 'pending',
        'parameters' => ['filters' => [], 'selected_ids' => [$first->id, $second->id], 'package_type' => 'S Box'],
    ]);

    $path = app(FinancialExportWriter::class)->write($task, fn (int $progress) => null);
    $workbook = IOFactory::load(Storage::disk('local')->path($path));
    $sheet = $workbook->getSheetByName('الشحنات');
    $template = IOFactory::load(resource_path('templates/CustomerShipmentsImportTemplate.xlsx'));

    expect($workbook->getSheetNames())->toBe(['الشحنات', 'التعليمات'])
        ->and($sheet->getRightToLeft())->toBeTrue()
        ->and($sheet->rangeToArray('A1:K1')[0])->toBe(['اسم المستلم', 'رمز النداء', 'رقم التليفون', 'خط العرض', 'خط الطول', 'تفاصيل العنوان', 'صندوق / ظرف', 'سعر المنتج', 'العملة', 'ملاحظة العميل', 'نوع الدفع'])
        ->and($sheet->rangeToArray('A2:K2')[0])->toBe($template->getSheetByName('الشحنات')->rangeToArray('A2:K2')[0])
        ->and($template->getSheetByName('الشحنات')->getCell('A4')->getValue())->toBeNull()
        ->and($sheet->getCell('A3')->getValue())->toBe('عمر سالم خالد')
        ->and($sheet->getCell('C3')->getValue())->toBe('933123456')
        ->and($sheet->getCell('C3')->getDataType())->toBe(DataType::TYPE_STRING)
        ->and($sheet->getCell('D3')->getValue())->toBeNull()
        ->and($sheet->getCell('E3')->getValue())->toBeNull()
        ->and($sheet->getCell('G3')->getValue())->toBe('S Box')
        ->and((string) $sheet->getCell('H3')->getValue())->toBe('2000')
        ->and($sheet->getCell('H3')->getDataType())->toBe(DataType::TYPE_NUMERIC)
        ->and($sheet->getCell('I3')->getValue())->toBe('SYP')
        ->and($sheet->getCell('K3')->getValue())->toBe('مسبق الدفع')
        ->and($sheet->getCell('A4')->getValue())->toBe('ليلى أحمد حسن')
        ->and((string) $sheet->getCell('H4')->getValue())->toBe('25')
        ->and($sheet->getCell('K4')->getValue())->toBe('الدفع عند الاستلام')
        ->and($sheet->getDataValidation('G3:G20')->getType())->toBe('list')
        ->and($sheet->getDataValidation('I3:I20')->getType())->toBe('list')
        ->and($sheet->getDataValidation('K3:K20')->getType())->toBe('list');
});

test('shipping company export rejects pending selected orders and requires permission', function () {
    Bus::fake();
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $user->givePermissionTo('orders.view');
    $pending = Order::factory()->create(['status' => OrderStatus::Pending, 'payment_status' => PaymentStatus::Unpaid]);

    Livewire::actingAs($user)->test(Index::class)
        ->set('selectedIds', [$pending->id])
        ->call('exportForShippingCompany', 'selected')
        ->assertHasErrors(['selectedIds']);
    expect(BackgroundTask::query()->where('kind', 'shipping_company_import')->count())->toBe(0);

    Livewire::actingAs(User::factory()->create())->test(Index::class)
        ->call('exportForShippingCompany')->assertForbidden();
});
