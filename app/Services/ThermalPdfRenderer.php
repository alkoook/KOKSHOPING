<?php

namespace App\Services;

use DomainException;
use Illuminate\Support\Facades\File;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class ThermalPdfRenderer
{
    public function render(string $html, int $paperWidth, int $margin): string
    {
        $tempDir = storage_path('app/private/mpdf-temp');
        File::ensureDirectoryExists($tempDir, 0700, true);
        $create = static fn (float $height): Mpdf => new Mpdf([
            'mode' => 'utf-8', 'format' => [$paperWidth, $height], 'default_font' => 'dejavusans',
            'margin_left' => $margin, 'margin_right' => $margin, 'margin_top' => 3, 'margin_bottom' => 3,
            'tempDir' => $tempDir,
        ]);
        $probe = $create(1000);
        $probe->SetDirectionality('rtl');
        $probe->WriteHTML($html);
        if ($probe->page !== 1) {
            throw new DomainException('المستند أطول من صفحة إيصال واحدة؛ راجع معاينة الطباعة.');
        }

        $document = $create(max(40, min(1000, ceil($probe->y + 8))));
        $document->SetDirectionality('rtl');
        $document->WriteHTML($html);
        if ($document->page !== 1) {
            throw new DomainException('تجاوز محتوى الإيصال عرض أو طول الورق المحدد.');
        }

        return $document->Output('', Destination::STRING_RETURN);
    }
}
