<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\BackgroundTask;
use App\Models\Order;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use ZipArchive;

class OrderShippingCompanyExportService
{
    public const PACKAGE_TYPES = ['Ton', 'S Box', 'M Box', 'L Box', 'XL Box', 'XXL Box', 'ظرف', 'كونتينر', '50'];

    public function __construct(private OrderShippingManifestService $manifests, private PhoneNormalizer $phones) {}

    /** @param callable(int): void $progress */
    public function write(BackgroundTask $task, callable $progress): string
    {
        $template = resource_path('templates/CustomerShipmentsImportTemplate.xlsx');
        if (! is_file($template)) {
            throw new RuntimeException('قالب شركة التوصيل غير متاح.');
        }

        $packageType = (string) ($task->parameters['package_type'] ?? 'S Box');
        if (! in_array($packageType, self::PACKAGE_TYPES, true)) {
            throw new RuntimeException('نوع الطرد المحدد غير متاح.');
        }

        $filters = $task->parameters['filters'] ?? [];
        $selectedIds = $task->parameters['selected_ids'] ?? [];
        $query = $this->manifests->query($filters, $selectedIds)
            ->whereIn('status', array_map(fn (OrderStatus $status): string => $status->value, OrderStatus::printable()))
            ->with(['salesInvoice', 'shippingArea']);

        $partFiles = [];
        $workbook = null;
        $row = 3;
        $count = 0;
        try {
            foreach ($query->lazyById(250) as $order) {
                if ($workbook === null) {
                    $workbook = $this->loadTemplate($template);
                }
                if ($row > 5002) {
                    $partFiles[] = $this->savePart($workbook);
                    $workbook = $this->loadTemplate($template);
                    $row = 3;
                    $progress(min(95, 5 + intdiv($count, 50)));
                }
                $this->fillRow($workbook->getSheetByName('الشحنات'), $row, $order, $packageType);
                $row++;
                $count++;
            }
            if ($workbook === null) {
                throw new RuntimeException('لا توجد طلبات شحن مؤهلة تطابق المرشحات.');
            }
            $partFiles[] = $this->savePart($workbook);

            Storage::disk('local')->makeDirectory('private/background-reports');
            $path = 'private/background-reports/'.$task->id.(count($partFiles) === 1 ? '.xlsx' : '.zip');
            if (count($partFiles) === 1) {
                if (! copy($partFiles[0], Storage::disk('local')->path($path))) {
                    throw new RuntimeException('تعذّر حفظ ملف شركة التوصيل.');
                }

                return $path;
            }

            $zip = new ZipArchive;
            if ($zip->open(Storage::disk('local')->path($path), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('تعذّر إنشاء أجزاء ملف شركة التوصيل.');
            }
            try {
                foreach ($partFiles as $index => $file) {
                    $zip->addFile($file, 'شحنات-'.($index + 1).'.xlsx');
                }
            } finally {
                $zip->close();
            }

            return $path;
        } finally {
            if ($workbook !== null) {
                $workbook->disconnectWorksheets();
            }
            foreach ($partFiles as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    private function loadTemplate(string $template): Spreadsheet
    {
        $workbook = IOFactory::load($template);
        $this->clearShipmentRecords($workbook);

        return $workbook;
    }

    private function clearShipmentRecords(Spreadsheet $workbook): void
    {
        $sheet = $workbook->getSheetByName('الشحنات');
        for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
            foreach (range('A', 'K') as $column) {
                $sheet->getCell($column.$row)->setValue(null);
            }
        }
    }

    private function fillRow(Worksheet $sheet, int $row, Order $order, string $packageType): void
    {
        if ($order->shippingArea === null) {
            throw new RuntimeException('منطقة التوصيل المختارة غير موجودة للطلب '.$order->order_number.'. صحّح المنطقة قبل التصدير.');
        }
        $phone = ltrim($this->phones->normalize((string) $order->customer_phone), '+');
        if (preg_match('/^963([1-9]\d{8})$/', $phone, $matches) !== 1) {
            throw new RuntimeException('رقم هاتف الطلب '.$order->order_number.' ليس رقماً سورياً صالحاً للشحن.');
        }

        $invoice = $order->salesInvoice;
        $paid = $invoice === null ? '0.0000' : (string) $invoice->paid_total;
        if ($invoice !== null && $order->payment_status === PaymentStatus::Paid
            && bccomp($paid, (string) $order->grand_total, 4) < 0) {
            throw new RuntimeException('حالة دفع الطلب '.$order->order_number.' لا تطابق المبلغ المسدد في فاتورته. راجع التسوية قبل التصدير.');
        }
        $fullyPaid = $invoice === null
            ? $order->payment_status === PaymentStatus::Paid
            : bccomp($paid, (string) $order->grand_total, 4) >= 0;
        $merchandise = bcsub((string) $order->grand_total, (string) $order->shipping_total, 4);
        $outstanding = $fullyPaid ? '0.0000' : bcsub($merchandise, $paid, 4);
        if (bccomp($outstanding, '0', 4) < 0) {
            $outstanding = '0.0000';
        }
        if (bccomp($paid, '0', 4) > 0 && bccomp($paid, (string) $order->grand_total, 4) < 0
            && bccomp((string) $order->shipping_total, '0', 4) > 0) {
            throw new RuntimeException('الطلب '.$order->order_number.' مدفوع جزئياً ولا يوجد تحديد موثق للجزء المسدد من أجرة الشحن. حدّد جهة دفع أجرة الشحن قبل تصديره.');
        }

        if ($row > 502) {
            foreach (range('A', 'K') as $column) {
                $sheet->duplicateStyle($sheet->getStyle($column.'502'), $column.$row);
            }
        }

        $address = trim($order->shippingArea->name).'، '.trim((string) $order->shipping_address);
        $values = [
            'A' => (string) $order->customer_name,
            'B' => '+963',
            'C' => $matches[1],
            'F' => $address,
            'G' => $packageType,
            'I' => $order->currency,
            'J' => trim($order->order_number.($order->notes ? ' — '.$order->notes : '')),
            'K' => bccomp((string) $order->shipping_total, '0', 4) === 0 || $fullyPaid ? 'مسبق الدفع' : 'الدفع عند الاستلام',
        ];
        foreach ($values as $column => $value) {
            $sheet->getCell($column.$row)->setValueExplicit($value, DataType::TYPE_STRING);
        }
        $sheet->getCell('D'.$row)->setValue(null);
        $sheet->getCell('E'.$row)->setValue(null);
        $sheet->getCell('H'.$row)->setValueExplicit($outstanding, DataType::TYPE_NUMERIC);
    }

    private function savePart(Spreadsheet $workbook): string
    {
        $temporary = tempnam(sys_get_temp_dir(), 'kokilo-shipping-');
        if ($temporary === false) {
            throw new RuntimeException('تعذّر إنشاء ملف شحن مؤقت.');
        }
        try {
            $sheet = $workbook->getSheetByName('الشحنات');
            foreach (['G', 'I', 'K'] as $column) {
                $existing = $sheet->getDataValidation($column.'21:'.$column.'502');
                $sheet->setDataValidation($column.'3:'.$column.'20', clone $existing);
                $sheet->setDataValidation($column.'503:'.$column.'5002', clone $existing);
            }
            (new Xlsx($workbook))->save($temporary);

            return $temporary;
        } finally {
            $workbook->disconnectWorksheets();
        }
    }
}
