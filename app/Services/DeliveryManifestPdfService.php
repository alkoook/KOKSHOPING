<?php

namespace App\Services;

use App\Models\DeliveryBatch;
use Dompdf\Dompdf;
use Dompdf\Options;

class DeliveryManifestPdfService
{
    public function render(DeliveryBatch $batch): string
    {
        $batch->load(['courier', 'assignments.order.items']);
        $logo = base64_encode(file_get_contents(public_path('images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png')));
        $html = view('livewire.admin.delivery.manifest', ['batch' => $batch, 'logo' => $logo])->render();
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();

        return $pdf->output();
    }
}
