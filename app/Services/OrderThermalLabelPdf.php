<?php

namespace App\Services;

use App\Models\Order;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class OrderThermalLabelPdf
{
    /** @param Collection<int, Order> $orders
     * @param  array<int, string>  $amountsDue
     */
    public function render(Collection $orders, array $amountsDue): string
    {
        $tempDir = storage_path('app/private/mpdf-temp');
        File::ensureDirectoryExists($tempDir, 0700, true);
        $document = null;

        foreach ($orders->values() as $index => $order) {
            $html = view('admin.orders.thermal-receipt', [
                'order' => $order,
                'amountDue' => $amountsDue[$order->id],
                'pdf' => true,
            ])->render();
            $height = $this->measureHeight($html, $tempDir);
            if ($document === null) {
                $document = new Mpdf([
                    'mode' => 'utf-8', 'format' => [80, $height], 'default_font' => 'dejavusans',
                    'margin_left' => 4, 'margin_right' => 4, 'margin_top' => 3, 'margin_bottom' => 3,
                    'tempDir' => $tempDir,
                ]);
                $document->SetDirectionality('rtl');
                $document->SetAutoPageBreak(true, 3);
            } else {
                $document->AddPageByArray(['orientation' => 'P', 'newformat' => [80, $height]]);
            }
            $document->WriteHTML($html);
            if ($document->page !== $index + 1) {
                throw new DomainException('الإيصال أطول من صفحة PDF المتاحة؛ راجع معاينة الطباعة.');
            }
        }

        return $document->Output('', Destination::STRING_RETURN);
    }

    private function measureHeight(string $html, string $tempDir): float
    {
        $probe = new Mpdf([
            'mode' => 'utf-8', 'format' => [80, 1000], 'default_font' => 'dejavusans',
            'margin_left' => 4, 'margin_right' => 4, 'margin_top' => 3, 'margin_bottom' => 3,
            'tempDir' => $tempDir,
        ]);
        $probe->SetDirectionality('rtl');
        $probe->WriteHTML($html);

        if ($probe->page !== 1) {
            throw new DomainException('إيصال الطلب طويل جداً لإنشاء PDF واحد.');
        }

        return max(40, min(1000, ceil($probe->y + 8)));
    }
}
