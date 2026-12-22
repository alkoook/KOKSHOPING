<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Livewire\Admin\Orders\Index;
use App\Models\BackgroundTask;
use App\Models\Order;
use App\Models\SalesInvoice;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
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
    $method = ShippingMethod::query()->create(['name' => 'توصيل تجريبي', 'is_active' => true]);
    $damascus = ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'دمشق', 'price' => '0.0000', 'currency_code' => 'SYP', 'is_active' => true]);
    $aleppo = ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'حلب', 'price' => '3.0000', 'currency_code' => 'USD', 'is_active' => true]);
    $first = Order::factory()->create([
        'status' => OrderStatus::Confirmed,
        'shipping_area_id' => $damascus->id,
        'customer_name' => 'عمر سالم خالد', 'customer_phone' => '0933123456',
        'shipping_city' => 'غير موثوق', 'shipping_area' => 'المزة', 'shipping_address' => 'شارع النور بناء 5',
        'notes' => 'يرجى الاتصال قبل الوصول', 'currency' => 'SYP',
        'subtotal' => '2500.0000', 'discount_total' => '500.0000',
        'shipping_total' => '0.0000', 'grand_total' => '2000.0000',
    ]);
    $second = Order::factory()->create([
        'status' => OrderStatus::Shipped,
        'shipping_area_id' => $aleppo->id,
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
        ->and($sheet->rangeToArray('A2:K2')[0])->toBe(array_fill(0, 11, null))
        ->and($template->getSheetByName('الشحنات')->getCell('A4')->getValue())->toBeNull()
        ->and($sheet->getCell('A3')->getValue())->toBe('عمر سالم خالد')
        ->and($sheet->getCell('B3')->getValue())->toBe('+963')
        ->and($sheet->getCell('B3')->getDataType())->toBe(DataType::TYPE_STRING)
        ->and($sheet->getCell('C3')->getValue())->toBe('933123456')
        ->and($sheet->getCell('C3')->getDataType())->toBe(DataType::TYPE_STRING)
        ->and($sheet->getCell('D3')->getValue())->toBeNull()
        ->and($sheet->getCell('E3')->getValue())->toBeNull()
        ->and($sheet->getCell('G3')->getValue())->toBe('S Box')
        ->and($sheet->getCell('F3')->getValue())->toBe('دمشق، شارع النور بناء 5')
        ->and((string) $sheet->getCell('H3')->getValue())->toBe('2000')
        ->and($sheet->getCell('H3')->getDataType())->toBe(DataType::TYPE_NUMERIC)
        ->and($sheet->getCell('I3')->getValue())->toBe('SYP')
        ->and($sheet->getCell('K3')->getValue())->toBe('مسبق الدفع')
        ->and($sheet->getCell('A4')->getValue())->toBe('ليلى أحمد حسن')
        ->and($sheet->getCell('F4')->getValue())->toBe('حلب، البناء 12 الطابق 2')
        ->and((string) $sheet->getCell('H4')->getValue())->toBe('25')
        ->and($sheet->getCell('K4')->getValue())->toBe('الدفع عند الاستلام')
        ->and($sheet->getDataValidation('G3:G20')->getType())->toBe('list')
        ->and($sheet->getDataValidation('I3:I20')->getType())->toBe('list')
        ->and($sheet->getDataValidation('K3:K20')->getType())->toBe('list');
    foreach (range('A', 'K') as $column) {
        expect($sheet->getColumnDimension($column)->getWidth())->toBe($template->getSheetByName('الشحنات')->getColumnDimension($column)->getWidth());
        foreach ([1, 2, 3] as $row) {
            expect($sheet->getStyle($column.$row)->getHashCode())->toBe($template->getSheetByName('الشحنات')->getStyle($column.$row)->getHashCode());
        }
    }
    foreach ([1, 2, 3] as $row) {
        expect($sheet->getRowDimension($row)->getRowHeight())->toBe($template->getSheetByName('الشحنات')->getRowDimension($row)->getRowHeight());
    }
    expect(array_map(fn ($comment): string => $comment->getHashCode(), $sheet->getComments()))
        ->toBe(array_map(fn ($comment): string => $comment->getHashCode(), $template->getSheetByName('الشحنات')->getComments()));
    expect($workbook->getSheetByName('التعليمات')->rangeToArray('A1:D26'))->toBe($template->getSheetByName('التعليمات')->rangeToArray('A1:D26'));

    $exportedValues = collect($sheet->toArray(null, false, false))->flatten()->filter(fn ($value) => $value !== null)->values();
    expect($exportedValues)
        ->not->toContain('أحمد علي')
        ->not->toContain('دمشق - المزة - بناء 5 - الطابق 2')
        ->not->toContain('Ton')
        ->not->toContain(33.5138)
        ->not->toContain(36.2765);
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

test('carrier export blocks orders without a selected delivery area instead of guessing the governorate', function () {
    Storage::fake('local');
    $order = Order::factory()->create([
        'status' => OrderStatus::Confirmed, 'customer_phone' => '0933123456',
        'shipping_city' => 'دمشق', 'shipping_address' => 'شارع الاختبار بناء 5',
    ]);
    $task = BackgroundTask::query()->create([
        'user_id' => User::factory()->create()->id, 'kind' => 'shipping_company_import', 'format' => 'xlsx',
        'request_hash' => hash('sha256', 'missing-area'), 'status' => 'pending',
        'parameters' => ['filters' => [], 'selected_ids' => [$order->id], 'package_type' => 'S Box'],
    ]);

    expect(fn () => app(FinancialExportWriter::class)->write($task, fn (int $progress) => null))
        ->toThrow(RuntimeException::class, 'منطقة التوصيل المختارة غير موجودة');
});

test('carrier export blocks ambiguous partially paid shipping fees rather than charging twice', function () {
    Storage::fake('local');
    $method = ShippingMethod::query()->create(['name' => 'توصيل تجريبي', 'is_active' => true]);
    $area = ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'دمشق', 'price' => '3.0000', 'currency_code' => 'USD', 'is_active' => true]);
    $order = Order::factory()->create([
        'status' => OrderStatus::Shipped, 'customer_phone' => '0933123456',
        'shipping_area_id' => $area->id, 'shipping_address' => 'شارع الاختبار بناء 5',
        'subtotal' => '25.0000', 'shipping_total' => '3.0000', 'grand_total' => '28.0000',
    ]);
    SalesInvoice::factory()->create(['order_id' => $order->id, 'grand_total' => '28.0000', 'paid_total' => '5.0000']);
    $task = BackgroundTask::query()->create([
        'user_id' => User::factory()->create()->id, 'kind' => 'shipping_company_import', 'format' => 'xlsx',
        'request_hash' => hash('sha256', 'partial-shipping'), 'status' => 'pending',
        'parameters' => ['filters' => [], 'selected_ids' => [$order->id], 'package_type' => 'S Box'],
    ]);

    expect(fn () => app(FinancialExportWriter::class)->write($task, fn (int $progress) => null))
        ->toThrow(RuntimeException::class, 'مدفوع جزئياً');

    $order->update(['payment_status' => PaymentStatus::Paid]);
    expect(fn () => app(FinancialExportWriter::class)->write($task, fn (int $progress) => null))
        ->toThrow(RuntimeException::class, 'لا تطابق المبلغ المسدد');
});
