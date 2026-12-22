<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\BackgroundTask;
use App\Models\Courier;
use App\Models\DeliveryBatch;
use App\Models\ExpenseCategory;
use App\Models\SalesInvoice;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use ZipArchive;

class FinancialExportWriter
{
    public function __construct(private AccountingReportService $reports, private ReportCenterService $center, private DeliveryManifestPdfService $manifests, private OrderShippingCompanyExportService $shippingCompany) {}

    /** @param callable(int): void $progress */
    public function write(BackgroundTask $task, callable $progress): string
    {
        $format = $task->format;
        if (! in_array($format, ['xlsx', 'pdf'], true)) {
            throw new RuntimeException('صيغة التقرير غير مدعومة.');
        }

        if ($task->kind === 'shipping_company_import' || ($task->kind === 'orders_manifest' && $format === 'xlsx')) {
            if ($format !== 'xlsx') {
                throw new RuntimeException('ملف شركة التوصيل متاح بصيغة XLSX فقط.');
            }

            return $this->shippingCompany->write($task, $progress);
        }

        if ($task->kind === 'delivery_manifest') {
            if ($format !== 'pdf') {
                throw new RuntimeException('كشف التوصيل متاح بصيغة PDF فقط.');
            }
            $batch = DeliveryBatch::query()->findOrFail($task->parameters['batch_id']);
            $path = 'private/background-reports/'.$task->id.'.pdf';
            Storage::disk('local')->makeDirectory('private/background-reports');
            if (! Storage::disk('local')->put($path, $this->manifests->render($batch))) {
                throw new RuntimeException('تعذّر حفظ كشف التوصيل.');
            }

            return $path;
        }

        [$headers, $rows, $numericFrom, $basis, $summary, $comparison] = $this->rows($task) + [null, null, null, $task->parameters['currency'], [], []];
        $reportTitle = $task->displayKind();
        $summaryText = collect($summary)->map(fn (string $value, string $label): string => $label.': '.$value)->implode('، ');
        $comparisonText = collect($comparison)->map(fn (string $value, string $label): string => $label.': '.$value)->implode('، ');
        $selectedFilters = $this->filterDescription($task->parameters['filters'] ?? []);
        $metadata = implode("\n", array_filter([
            'الفترة: '.$task->parameters['from'].' — '.$task->parameters['to'],
            $basis,
            filled($task->parameters['search'] ?? null) ? 'البحث: '.$task->parameters['search'] : '',
            $selectedFilters,
            'تاريخ التصدير: '.now()->timezone(config('app.business_timezone'))->format('Y-m-d H:i'),
            $summaryText,
            $comparisonText !== '' ? 'الفترة السابقة: '.$comparisonText : '',
        ]));
        $path = 'private/background-reports/'.$task->id.'.'.$format;
        Storage::disk('local')->makeDirectory('private/background-reports');

        $partSize = $format === 'xlsx' ? 5000 : 200;
        $partFiles = [];
        $partRows = [];
        $total = 0;
        try {
            foreach ($rows as $row) {
                $partRows[] = $row;
                $total++;
                if (count($partRows) === $partSize) {
                    $partFiles[] = $this->writePart($format, $headers, $partRows, $numericFrom, $reportTitle, $metadata, count($partFiles) + 1);
                    $partRows = [];
                    $progress(min(95, 5 + (int) floor($total / 110)));
                }
            }
            if ($partRows !== [] || $partFiles === []) {
                $partFiles[] = $this->writePart($format, $headers, $partRows, $numericFrom, $reportTitle, $metadata, count($partFiles) + 1);
            }
            if (count($partFiles) === 1) {
                if (! copy($partFiles[0], Storage::disk('local')->path($path))) {
                    throw new RuntimeException('تعذّر حفظ ملف التقرير.');
                }

                return $path;
            }

            $archivePath = 'private/background-reports/'.$task->id.'.zip';
            $archive = new ZipArchive;
            if ($archive->open(Storage::disk('local')->path($archivePath), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('تعذّر إنشاء أرشيف أجزاء التقرير.');
            }
            try {
                foreach ($partFiles as $index => $file) {
                    if (! $archive->addFile($file, (string) preg_replace('/[^a-zA-Z0-9_-]+/', '-', $task->kind).'-'.($index + 1).'.'.$format)) {
                        throw new RuntimeException('تعذّر إضافة جزء التقرير إلى الأرشيف.');
                    }
                }
            } finally {
                $archive->close();
            }

            return $archivePath;
        } finally {
            foreach ($partFiles as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    /** @param list<string> $headers
     * @param  list<list<string>>  $rows
     */
    private function writePart(string $format, array $headers, array $rows, int $numericFrom, string $reportTitle, string $metadata, int $part): string
    {
        $temporary = tempnam(sys_get_temp_dir(), 'kokilo-report-');
        if ($temporary === false) {
            throw new RuntimeException('تعذّر إنشاء ملف مؤقت للتقرير.');
        }
        try {
            $partMetadata = $metadata."\n".'الجزء '.$part;
            if ($format === 'xlsx') {
                $spreadsheet = new Spreadsheet;
                try {
                    $sheet = $spreadsheet->getActiveSheet();
                    $sheet->setRightToLeft(true);
                    $sheet->setTitle($this->sheetTitle($reportTitle));
                    $spreadsheet->getProperties()->setTitle($reportTitle)->setSubject($reportTitle)->setCreator('KOKILO');
                    $this->setSheetRow($sheet, 1, [$reportTitle."\n".$partMetadata], PHP_INT_MAX);
                    $this->setSheetRow($sheet, 2, $headers, PHP_INT_MAX);
                    foreach ($rows as $index => $row) {
                        $this->setSheetRow($sheet, $index + 3, $row, $numericFrom);
                    }
                    $this->formatSheet($sheet, $headers, $rows, $reportTitle."\n".$partMetadata);
                    $this->addReportInformation($spreadsheet, $reportTitle, $partMetadata, count($rows));
                    $spreadsheet->setActiveSheetIndex(0);
                    (new Xlsx($spreadsheet))->save($temporary);
                } finally {
                    $spreadsheet->disconnectWorksheets();
                }
            } else {
                $body = '<h1>'.e($reportTitle).'</h1><p class="meta">'.nl2br(e($partMetadata)).'</p><table dir="rtl"><thead><tr>';
                $widths = $this->columnWidths($headers, $rows);
                $totalWidth = array_sum($widths);
                foreach ($headers as $index => $header) {
                    $width = round($widths[$index] / $totalWidth * 100, 2);
                    $body .= '<th style="width:'.$width.'%">'.e($header).'</th>';
                }
                $body .= '</tr></thead><tbody>';
                foreach ($rows as $row) {
                    $body .= '<tr>';
                    foreach ($row as $value) {
                        $text = (string) $value;
                        // Excel escaping is not needed in a PDF text cell.
                        if (preg_match("/^'[=+@-]/u", $text) === 1) {
                            $text = substr($text, 1);
                        }
                        $direction = preg_match('/\p{Arabic}/u', $text) === 1 ? 'rtl' : 'ltr';
                        $body .= '<td dir="'.$direction.'">'.nl2br(e($text)).'</td>';
                    }
                    $body .= '</tr>';
                }
                $html = '<!doctype html><html lang="ar" dir="rtl"><meta charset="UTF-8"><style>body{font-family:dejavusans;color:#29251f;font-size:10pt}h1{color:#3b1877;font-size:19pt;margin:0 0 4mm}.meta{font-size:10pt;line-height:1.5;color:#51465c}table{width:100%;border-collapse:collapse;overflow:wrap}th,td{border:0.2mm solid #ded5e3;padding:2mm;text-align:right;vertical-align:middle}th{background:#3b1877;color:#fff;font-weight:bold}td{background:#fff}tr{page-break-inside:avoid}</style>'.$body.'</tbody></table></html>';
                $pdf = app(ArabicReportPdf::class)->render($html, count($headers) > 10 ? 'A3' : 'A4');
                if (file_put_contents($temporary, $pdf) === false) {
                    throw new RuntimeException('تعذّرت كتابة جزء PDF.');
                }
            }

            return $temporary;
        } catch (\Throwable $exception) {
            unlink($temporary);
            throw $exception;
        }
    }

    /** @return array{list<string>, iterable<list<string>>, int} */
    private function rows(BackgroundTask $task): array
    {
        $from = $task->parameters['from'];
        $to = $task->parameters['to'];
        $currency = $task->parameters['currency'];

        if (in_array($task->kind, ['merchant_customer_debts', 'merchant_supplier_debts'], true)) {
            $customers = $task->kind === 'merchant_customer_debts';
            $search = (string) ($task->parameters['search'] ?? '');
            $selectedCurrency = (string) ($task->parameters['filters']['currency'] ?? '');
            $rows = (function () use ($customers, $search, $selectedCurrency): iterable {
                foreach (app(MerchantDebtService::class)->parties($customers, $search, $selectedCurrency)->lazy(250) as $party) {
                    yield [
                        $this->safeText($party->name), $party->currency_code,
                        (string) $party->invoiced, (string) $party->paid,
                        (string) $party->remaining, (string) ($party->earliest_due ?? 'غير محدد'),
                    ];
                }
            })();

            return [[
                $customers ? 'العميل' : 'المورد', 'العملة', 'إجمالي الفواتير المرحّلة',
                'المقبوض / المدفوع فعلياً', 'الذمم المتبقية', 'أقرب استحقاق',
            ], $rows, 3, 'المبالغ بالعملة الأصلية؛ الرصيد من الذمم المفتوحة المعترف بها', [], []];
        }

        if ($task->kind === 'orders_manifest') {
            $filters = $task->parameters['filters'] ?? [];
            $selectedIds = $task->parameters['selected_ids'] ?? [];
            $summary = app(OrderShippingManifestService::class)->summary($filters, $selectedIds);
            $summaryLabels = ['عدد الطلبات' => (string) $summary['count']];
            foreach ($summary['totals'] as $code => $amounts) {
                $summaryLabels['إجمالي الطلبات '.$code] = $amounts['orders'];
                $summaryLabels['المطلوب تحصيله '.$code] = $amounts['collect'];
            }
            $rows = (function () use ($filters, $selectedIds): iterable {
                foreach (app(OrderShippingManifestService::class)->rows($filters, $selectedIds) as $row) {
                    yield array_map(fn (string $value, int $index): string => $index === 3 ? $value : $this->safeText($value), $row, array_keys($row));
                }
            })();

            return [[
                'رقم الطلب', 'التاريخ', 'اسم العميل', 'رمز النداء', 'الهاتف', 'المحافظة', 'العنوان التفصيلي', 'خطوط الطول', 'خطوط العرض',
                'المنتجات والكميات', 'ملاحظات العميل', 'شركة/طريقة الشحن', 'طريقة الدفع', 'إجمالي الطلب',
                'المطلوب تحصيله', 'العملة', 'حالة التوصيل', 'مصدر الطلب',
            ], $rows, 14, 'المبالغ بالعملة الأصلية لكل طلب', $summaryLabels, []];
        }

        if (str_starts_with($task->kind, 'center:')) {
            $source = $this->center->exportSource(substr($task->kind, 7), $from, $to, $currency, $task->parameters['search'] ?? '', $task->parameters['filters'] ?? []);
            $keys = array_keys($source['columns']);
            $rows = (function () use ($source, $keys): iterable {
                foreach ($source['rows'] as $row) {
                    yield array_map(fn (string $key): string => $this->safeText((string) (data_get($row, $key) ?? '')), $keys);
                }
            })();

            return [array_values($source['columns']), $rows, PHP_INT_MAX, $source['basis'], $source['summary'], $source['comparison']];
        }

        return match ($task->kind) {
            'sales' => [
                ['رقم الفاتورة', 'التاريخ', 'العملة', 'الإجمالي', 'التكلفة', 'الربح', 'المدفوع'],
                SalesInvoice::query()->where('status', DocumentStatus::Posted)->where('currency', $currency)
                    ->whereBetween('invoice_date', [$from, $to])->orderBy('id')->lazyById(250)
                    ->map(fn (SalesInvoice $invoice): array => [$this->safeText($invoice->invoice_number), $invoice->invoice_date->toDateString(), $invoice->currency, $invoice->grand_total, $invoice->cost_total, $invoice->profit_total, $invoice->paid_total]),
                4,
            ],
            'trial_balance' => [
                ['رقم الحساب', 'الحساب', 'المدين الختامي', 'الدائن الختامي', 'العملة'],
                $this->reports->trialBalance($from, $to, $currency)['accounts']->map(fn (array $row): array => [$this->safeText($row['account']->code), $this->safeText($row['account']->name), $row['closing_debit'], $row['closing_credit'], $currency]),
                3,
            ],
            'income_statement' => $this->statementRows($from, $to, $currency),
            'balance_sheet' => $this->balanceRows($to, $currency),
            'cash_flow' => $this->cashRows($from, $to, $currency),
            'aging' => $this->agingRows($to),
            default => throw new RuntimeException('نوع التقرير غير مدعوم.'),
        };
    }

    private function statementRows(string $from, string $to, string $currency): array
    {
        $statement = $this->reports->incomeStatement($this->reports->trialBalance($from, $to, $currency));

        return [['البند', 'القيمة', 'العملة'], [
            ['الإيرادات', $statement['revenue'], $currency],
            ['المصروفات', $statement['expenses'], $currency],
            ['صافي النتيجة', $statement['net_income'], $currency],
        ], 2];
    }

    private function balanceRows(string $to, string $currency): array
    {
        $balance = $this->reports->balanceSheet($to, $currency);
        $labels = ['assets' => 'الأصول', 'liabilities' => 'الخصوم', 'equity' => 'حقوق الملكية', 'retained_earnings' => 'الأرباح غير المقفلة', 'liabilities_and_equity' => 'الخصوم وحقوق الملكية', 'difference' => 'فرق التوازن'];
        $rows = [];
        foreach ($labels as $key => $label) {
            $rows[] = [$label, $balance[$key], $currency];
        }

        return [['البند', 'القيمة', 'العملة'], $rows, 2];
    }

    private function cashRows(string $from, string $to, string $currency): array
    {
        $rows = [];
        foreach ($this->reports->classifiedCashFlow($from, $to) as $activity => $amounts) {
            $rows[] = [$activity, $amounts['receipts'], $amounts['disbursements'], $amounts['net'], $currency];
        }

        return [['النشاط', 'المقبوضات', 'المدفوعات', 'الصافي', 'العملة'], $rows, 2];
    }

    private function agingRows(string $to): array
    {
        $rows = [];
        foreach ($this->reports->agingAsOf($to) as $aging) {
            $rows[] = [$aging['type'], $aging['currency'], $aging['not_due'], $aging['days_1_30'], $aging['days_31_60'], $aging['days_61_90'], $aging['days_over_90'], $aging['total']];
        }

        return [['النوع', 'العملة', 'غير مستحق', '1–30', '31–60', '61–90', 'أكثر من 90', 'الإجمالي'], $rows, 3];
    }

    private function sheetTitle(string $title): string
    {
        $title = str_replace([':', '\\', '/', '?', '*', '[', ']'], ' ', $title);
        $title = trim($title, " '\t\n\r");

        return mb_substr($title !== '' ? $title : 'تفاصيل التقرير', 0, 31);
    }

    private function addReportInformation(Spreadsheet $spreadsheet, string $reportTitle, string $metadata, int $rowCount): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('بيانات التقرير');
        $sheet->setRightToLeft(true);
        $rows = [
            ['اسم التقرير', $reportTitle],
            ['عدد صفوف هذا الجزء', (string) $rowCount],
        ];
        foreach (explode("\n", $metadata) as $line) {
            if (trim($line) === '') {
                continue;
            }
            // Metadata can contain a date/time or several totals; split only a leading label.
            $parts = explode(': ', $line, 2);
            $rows[] = count($parts) === 2 ? $parts : ['بيان', $line];
        }
        $headers = ['البيان', 'التفاصيل'];
        $this->setSheetRow($sheet, 1, [$reportTitle], PHP_INT_MAX);
        $this->setSheetRow($sheet, 2, $headers, PHP_INT_MAX);
        foreach ($rows as $index => $row) {
            $this->setSheetRow($sheet, $index + 3, $row, PHP_INT_MAX);
        }
        $this->formatSheet($sheet, $headers, $rows, $reportTitle);
    }

    /** Use bounded content-based widths so long addresses wrap instead of stretching the entire report. */
    private function columnWidths(array $headers, array $rows): array
    {
        $widths = [];
        foreach ($headers as $index => $header) {
            $minimum = match ($header) {
                'العنوان التفصيلي', 'العنوان', 'المنتجات والكميات', 'ملاحظات العميل' => 28,
                'اسم العميل', 'العميل', 'المورد', 'الحساب', 'البند' => 22,
                'رقم الطلب', 'رقم الفاتورة', 'الهاتف', 'التاريخ', 'حالة التوصيل' => 19,
                default => 13,
            };
            $widths[$index] = max($minimum, min(48, mb_strwidth($header, 'UTF-8') + 4));
        }
        foreach ($rows as $row) {
            foreach ($headers as $index => $header) {
                $lines = preg_split('/\R/u', (string) ($row[$index] ?? '')) ?: [''];
                foreach ($lines as $line) {
                    $widths[$index] = max($widths[$index], min(48, mb_strwidth($line, 'UTF-8') + 4));
                }
            }
        }

        return $widths;
    }

    private function formatSheet(Worksheet $sheet, array $headers, array $rows, string $metadata): void
    {
        $lastColumn = Coordinate::stringFromColumnIndex(count($headers));
        $lastRow = count($rows) + 2;
        $widths = $this->columnWidths($headers, $rows);
        foreach ($widths as $index => $width) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($index + 1))->setWidth($width);
        }
        $sheet->mergeCells('A1:'.$lastColumn.'1');
        $sheet->getStyle('A1:'.$lastColumn.$lastRow)->getAlignment()
            ->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getStyle('A1:'.$lastColumn.'1')->getFont()->setBold(true)->getColor()->setARGB('FF3B1877');
        $headerStyle = $sheet->getStyle('A2:'.$lastColumn.'2');
        $headerStyle->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $headerStyle->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF3B1877');
        $sheet->getRowDimension(2)->setRowHeight(34);
        $metaLines = 0;
        foreach (explode("\n", $metadata) as $line) {
            $metaLines += max(1, (int) ceil(mb_strwidth($line, 'UTF-8') / max(10, array_sum($widths) * 0.8)));
        }
        $sheet->getRowDimension(1)->setRowHeight(min(409, max(32, $metaLines * 17 + 8)));
        foreach ($rows as $index => $row) {
            $lines = 1;
            foreach ($headers as $column => $header) {
                $cellLines = 0;
                foreach (preg_split('/\R/u', (string) ($row[$column] ?? '')) ?: [''] as $line) {
                    $cellLines += max(1, (int) ceil(mb_strwidth($line, 'UTF-8') / max(1, $widths[$column] - 4)));
                }
                $lines = max($lines, $cellLines);
            }
            $sheet->getRowDimension($index + 3)->setRowHeight(min(409, max(24, 17 * $lines + 6)));
        }
        $sheet->freezePane('A3');
        $sheet->setAutoFilter('A2:'.$lastColumn.$lastRow);
    }

    private function filterDescription(array $filters): string
    {
        $labels = [
            'search' => 'البحث', 'status' => 'حالة الطلب', 'payment_status' => 'حالة الدفع',
            'from' => 'من', 'to' => 'إلى', 'area_id' => 'المنطقة',
            'shipping_method_id' => 'طريقة الشحن', 'warehouse_id' => 'المستودع',
            'payment_method' => 'طريقة الدفع', 'courier_id' => 'المندوب',
            'category_id' => 'فئة المصروف', 'currency' => 'العملة',
        ];
        $parts = [];
        foreach ($filters as $key => $value) {
            if (! isset($labels[$key]) || ! filled($value)) {
                continue;
            }
            $value = (string) $value;
            $display = match ($key) {
                'status' => OrderStatus::tryFrom($value)?->label(),
                'payment_status' => PaymentStatus::tryFrom($value)?->label(),
                'payment_method' => PaymentMethod::tryFrom($value)?->label(),
                'area_id' => ShippingArea::query()->find($value)?->name,
                'shipping_method_id' => ShippingMethod::query()->find($value)?->name,
                'warehouse_id' => Warehouse::query()->find($value)?->name,
                'courier_id' => Courier::query()->find($value)?->name,
                'category_id' => ExpenseCategory::query()->find($value)?->name,
                default => $value,
            };
            $parts[] = $labels[$key].': '.($display ?? 'غير متاح');
        }

        return implode(' | ', $parts);
    }

    private function setSheetRow($sheet, int $number, array $values, int $numericFrom): void
    {
        foreach ($values as $index => $value) {
            $cell = Coordinate::stringFromColumnIndex($index + 1).$number;
            $text = (string) $value;
            $isNumber = $index + 1 >= $numericFrom && preg_match('/^-?\d+(?:\.\d+)?$/', $text) === 1;
            $sheet->setCellValueExplicit($cell, $text, $isNumber ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
        }
    }

    private function safeText(string $value): string
    {
        return preg_match('/^[\s]*[=+\-@]/u', $value) ? "'".$value : $value;
    }
}
