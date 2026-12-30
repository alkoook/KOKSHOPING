<?php

namespace App\Services;

use App\Models\DeliveryBatch;

class DeliveryManifestPdfService
{
    public function render(DeliveryBatch $batch): string
    {
        $batch->load(['courier', 'assignments.order.items']);
        $logoPath = public_path('images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png');
        $logo = is_readable($logoPath) ? base64_encode(file_get_contents($logoPath)) : '';
        $html = view('livewire.admin.delivery.manifest', ['batch' => $batch, 'logo' => $logo])->render();

        return app(ArabicReportPdf::class)->render($html);
    }
}
