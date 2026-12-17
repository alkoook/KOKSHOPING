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
     * @param  array{width: int, height: int, font: float, offset_x: float, offset_y: float}  $settings
     */
    public function render(Collection $orders, array $settings): string
    {
        $tempDir = storage_path('app/private/mpdf-temp');
        File::ensureDirectoryExists($tempDir, 0700, true);

        $document = new Mpdf([
            'mode' => 'utf-8',
            'format' => [$settings['width'], $settings['height']],
            'default_font' => 'dejavusans',
            'margin_left' => 1 + abs($settings['offset_x']),
            'margin_right' => 1 + abs($settings['offset_x']),
            'margin_top' => 1 + abs($settings['offset_y']),
            'margin_bottom' => 1 + abs($settings['offset_y']),
            'tempDir' => $tempDir,
        ]);
        $document->SetDirectionality('rtl');
        $document->SetAutoPageBreak(true, 1);
        $document->WriteHTML('<style>body{font-family:dejavusans;color:#111;direction:rtl;font-size:'.$settings['font'].'pt;line-height:1.13}p{margin:0 0 .45mm} .logo{height:3mm;width:auto;display:block;margin:0 auto .4mm}.number{text-align:center;font-weight:bold;font-size:7pt;margin-bottom:.6mm}.address{border-top:.2mm solid #111;padding-top:.45mm;word-wrap:break-word}</style>');

        $logoPath = public_path('images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png');
        if (! is_readable($logoPath)) {
            throw new DomainException('شعار KOKILO غير متاح؛ تعذّر إنشاء الملصق.');
        }
        $logo = 'data:image/png;base64,'.base64_encode(file_get_contents($logoPath));

        foreach ($orders->values() as $index => $order) {
            $maximumWordLength = max(1, (int) floor(($settings['width'] - 2 - 2 * abs($settings['offset_x'])) / ($settings['font'] * 25.4 / 72 * 0.65)));
            foreach ([$order->order_number, $order->customer_name, $order->customer_phone, $order->shipping_address] as $field) {
                foreach (preg_split('/\s+/u', (string) $field) ?: [] as $word) {
                    if (mb_strlen($word) > $maximumWordLength) {
                        throw new DomainException('توجد كلمة أطول من عرض الملصق. اختر مقاساً أكبر قبل إنشاء PDF.');
                    }
                }
            }

            if ($index > 0) {
                $document->AddPage();
            }

            $content = '<div style="position:relative;left:'.$settings['offset_x'].'mm;top:'.$settings['offset_y'].'mm">';
            $content .= '<img class="logo" src="'.$logo.'" alt="KOKILO">';
            $content .= '<div class="number" dir="ltr">'.e($order->order_number).'</div>';
            $content .= '<p><b>الاسم:</b> '.e($order->customer_name).'</p>';
            $content .= '<p><b>الهاتف:</b> <span dir="ltr">'.e($order->customer_phone).'</span></p>';
            $content .= '<p class="address"><b>العنوان:</b> '.e($order->shipping_address).'</p></div>';
            $document->WriteHTML($content);
        }

        if ($document->page !== $orders->count()) {
            throw new DomainException('محتوى أحد الملصقات لا يتسع للمقاس المحدد. اختر مقاساً أو خطاً مناسباً قبل تنزيل PDF.');
        }

        return $document->Output('', Destination::STRING_RETURN);
    }
}
