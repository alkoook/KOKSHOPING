<?php

use App\Models\BackgroundTask;
use App\Services\FinancialExportWriter;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

it('exports wide RTL Excel columns and preserves the report cell types', function () {
    $reflection = new ReflectionClass(FinancialExportWriter::class);
    $writer = $reflection->newInstanceWithoutConstructor();
    $path = $reflection->getMethod('writePart')->invoke(
        $writer, 'xlsx', ['رقم الطلب', 'الهاتف', 'العنوان التفصيلي', 'إجمالي الطلب'],
        [['ORD-2026-000001', "'+963900000000", 'عنوان طويل في دمشق يحتاج إلى مساحة مناسبة في كشف الشحن', '12.5000']],
        4, 'كشف شحن الطلبات', 'الفترة: 2026-12-13', 1,
    );
    try {
        $book = (new Xlsx)->load($path);
        try {
            $sheet = $book->getActiveSheet();
            expect($sheet->getRightToLeft())->toBeTrue()
                ->and($sheet->getTitle())->toBe('كشف شحن الطلبات')
                ->and($book->getProperties()->getTitle())->toBe('كشف شحن الطلبات')
                ->and($book->getSheetByName('بيانات التقرير')->getCell('B3')->getValue())->toBe('كشف شحن الطلبات')
                ->and($book->getSheetByName('بيانات التقرير')->getCell('B4')->getValue())->toBe('1')
                ->and($book->getSheetByName('بيانات التقرير')->getCell('B5')->getValue())->toBe('2026-12-13')
                ->and($sheet->getColumnDimension('A')->getWidth())->toBeGreaterThanOrEqual(19)
                ->and($sheet->getColumnDimension('B')->getWidth())->toBeGreaterThanOrEqual(19)
                ->and($sheet->getColumnDimension('C')->getWidth())->toBeGreaterThanOrEqual(28)
                ->and($sheet->getStyle('C3')->getAlignment()->getWrapText())->toBeTrue()
                ->and($sheet->getFreezePane())->toBe('A3')
                ->and($sheet->getCell('B3')->getDataType())->toBe(DataType::TYPE_STRING)
                ->and($sheet->getCell('D3')->getDataType())->toBe(DataType::TYPE_NUMERIC);
        } finally {
            $book->disconnectWorksheets();
        }
    } finally {
        unlink($path);
    }
});

it('renders an Arabic report with the new PDF engine', function () {
    $reflection = new ReflectionClass(FinancialExportWriter::class);
    $writer = $reflection->newInstanceWithoutConstructor();
    $path = $reflection->getMethod('writePart')->invoke(
        $writer, 'pdf', ['رقم الطلب', 'اسم العميل', 'العنوان التفصيلي', 'إجمالي الطلب'],
        [['ORD-2026-000001', 'عميل تجريبي', 'دمشق - شارع تجريبي', '12.5000']],
        4, 'كشف شحن الطلبات', 'الفترة: 2026-12-13', 1,
    );
    try {
        expect(file_get_contents($path, false, null, 0, 5))->toBe('%PDF-');
        expect(filesize($path))->toBeGreaterThan(1000);
    } finally {
        unlink($path);
    }
});

it('uses specific titles for legacy and report center exports', function () {
    foreach ([
        'sales' => 'فواتير المبيعات',
        'trial_balance' => 'ميزان المراجعة',
        'income_statement' => 'قائمة الدخل',
        'balance_sheet' => 'الميزانية العمومية',
        'cash_flow' => 'التدفقات النقدية',
        'aging' => 'أعمار الذمم',
        'center:purchases' => 'المشتريات',
        'center:inventory-movements' => 'حركة المخزون',
    ] as $kind => $title) {
        expect((new BackgroundTask(['kind' => $kind]))->displayKind())->toBe($title);
    }
});
