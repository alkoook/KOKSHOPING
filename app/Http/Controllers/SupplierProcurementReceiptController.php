<?php

namespace App\Http\Controllers;

use App\Models\SupplierProcurement;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SupplierProcurementReceiptController
{
    public function __invoke(SupplierProcurement $procurement): StreamedResponse
    {
        abort_unless($procurement->private_receipt_path !== null
            && str_starts_with($procurement->private_receipt_path, 'supplier-receipts/')
            && ! str_contains($procurement->private_receipt_path, '..'), 404);
        abort_unless(Storage::disk('local')->exists($procurement->private_receipt_path), 404);

        return Storage::disk('local')->download($procurement->private_receipt_path, 'supplier-receipt-'.$procurement->id);
    }
}
