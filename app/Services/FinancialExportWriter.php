<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Models\BackgroundTask;
use App\Models\DeliveryBatch;
use App\Models\SalesInvoice;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use ZipArchive;

class FinancialExportWriter
{
    public function __construct(private AccountingReportService $reports, private ReportCenterService $center, private DeliveryManifestPdfService $manifests) {}

    /** @param callable(int): void $progress */
    public function write(BackgroundTask $task, callable $progress): string
    {
        $format = $task->format;
        if (! in_array($format, ['xlsx', 'pdf'], true)) {
            throw new RuntimeException('صيغة التقرير غير مدعومة.');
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
        $centerSlug = str_starts_with($task->kind, 'center:') ? substr($task->kind, 7) : null;
        $reportTitle = match ($task->kind) {
            'orders_manifest' => 'كشف شحن الطلبات',
            'merchant_customer_debts' => 'إلي من العملاء',
            'merchant_supplier_debts' => 'عليي للموردين',
            default => $centerSlug === null ? 'تقرير كوكيلو' : ReportCenterService::CATALOG[$centerSlug][0],
        };
        $summaryText = collect($summary)->map(fn (string $value, string $label): string => $label.': '.$value)->implode('، ');
        $comparisonText = collect($comparison)->map(fn (string $value, string $label): string => $label.': '.$value)->implode('، ');
        $selectedFilters = collect($task->parameters['filters'] ?? [])->map(fn (string $value, string $key): string => $key.'='.$value)->implode('، ');
        $metadata = $reportTitle.' | '.$task->parameters['from'].' — '.$task->parameters['to'].' | '.$basis.' | '.($task->parameters['search'] ?? '').' | '.$selectedFilters.' | '.now()->format('Y-m-d H:i').' | '.$summaryText.' | الفترة السابقة: '.$comparisonText;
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
                    if (! $archive->addFile($file, 'kokilo-report-'.($index + 1).'.'.$format)) {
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
            $partMetadata = $metadata.' | الجزء '.$part;
            if ($format === 'xlsx') {
                $spreadsheet = new Spreadsheet;
                try {
                    $sheet = $spreadsheet->getActiveSheet();
                    $sheet->setRightToLeft(true);
                    $sheet->setTitle('تقرير كوكيلو');
                    $this->setSheetRow($sheet, 1, [$partMetadata], PHP_INT_MAX);
                    $this->setSheetRow($sheet, 2, $headers, PHP_INT_MAX);
                    foreach ($rows as $index => $row) {
                        $this->setSheetRow($sheet, $index + 3, $row, $numericFrom);
                    }
                    $sheet->getStyle('A2:'.Coordinate::stringFromColumnIndex(count($headers)).'2')->getFont()->setBold(true);
                    (new Xlsx($spreadsheet))->save($temporary);
                } finally {
                    $spreadsheet->disconnectWorksheets();
                }
            } else {
                $body = '<h1>'.e($reportTitle).'</h1><p>'.e($partMetadata).'</p><table><thead><tr>';
                foreach ($headers as $header) {
                    $body .= '<th>'.e($header).'</th>';
                }
                $body .= '</tr></thead><tbody>';
                foreach ($rows as $row) {
                    $body .= '<tr>';
                    foreach ($row as $value) {
                        $body .= '<td>'.e((string) $value).'</td>';
                    }
                    $body .= '</tr>';
                }
                $options = new Options;
                $options->set('isRemoteEnabled', false);
                $options->set('isPhpEnabled', false);
                $options->set('defaultFont', 'DejaVu Sans');
                $pdf = new Dompdf($options);
                $pdf->loadHtml('<!doctype html><html lang="ar" dir="rtl"><meta charset="UTF-8"><style>body{font-family:DejaVu Sans,sans-serif;color:#29251f;font-size:10px}h1{color:#3b1877;font-size:20px}table{width:100%;border-collapse:collapse;table-layout:fixed}th,td{border-bottom:1px solid #ddd;padding:6px;word-wrap:break-word;text-align:right}th{background:#f7f4ec}tr{page-break-inside:avoid}</style>'.$body.'</tbody></table></html>', 'UTF-8');
                $pdf->setPaper('A4', 'landscape');
                $pdf->render();
                if (file_put_contents($temporary, $pdf->output()) === false) {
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
                    yield array_map(fn (string $value): string => $this->safeText($value), $row);
                }
            })();

            return [[
                'رقم الطلب', 'التاريخ', 'اسم العميل', 'الهاتف', 'المحافظة', 'المنطقة', 'العنوان التفصيلي',
                'المنتجات والكميات', 'ملاحظات العميل', 'شركة/طريقة الشحن', 'طريقة الدفع', 'إجمالي الطلب',
                'المطلوب تحصيله', 'العملة', 'حالة التوصيل',
            ], $rows, 12, 'المبالغ بالعملة الأصلية لكل طلب', $summaryLabels, []];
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
