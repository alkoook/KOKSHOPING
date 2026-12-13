<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class ArabicReportPdf
{
    /** Render only trusted templates with escaped data, not arbitrary supplied HTML. */
    public function render(string $html, string $paper = 'A4'): string
    {
        $tempDir = storage_path('app/private/mpdf-temp');
        File::ensureDirectoryExists($tempDir, 0700, true);

        $pdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => $paper,
            'orientation' => 'L',
            'default_font' => 'dejavusans',
            'default_font_size' => 10,
            'margin_left' => 9,
            'margin_right' => 9,
            'margin_top' => 10,
            'margin_bottom' => 13,
            'margin_footer' => 5,
            'tempDir' => $tempDir,
        ]);
        $pdf->SetDirectionality('rtl');
        $pdf->shrink_tables_to_fit = 1;
        $pdf->SetHTMLFooter('<div style="font-family:dejavusans;font-size:9pt;color:#666;text-align:center">KOKILO | {PAGENO} / {nbpg}</div>');
        $pdf->WriteHTML($html);

        return $pdf->Output('', Destination::STRING_RETURN);
    }
}
