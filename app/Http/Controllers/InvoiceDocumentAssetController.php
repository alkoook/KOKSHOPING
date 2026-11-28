<?php

namespace App\Http\Controllers;

use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Services\InvoicePresentationService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class InvoiceDocumentAssetController
{
    public function settings(string $asset, InvoicePresentationService $presentation): Response
    {
        return $this->serve($presentation->currentAsset($asset));
    }

    public function sales(SalesInvoice $invoice, string $asset, InvoicePresentationService $presentation): Response
    {
        return $this->serve($this->invoiceAsset($invoice->presentation_snapshot, $asset) ?? $presentation->currentAsset($asset));
    }

    public function purchase(PurchaseInvoice $invoice, string $asset, InvoicePresentationService $presentation): Response
    {
        return $this->serve($this->invoiceAsset($invoice->presentation_snapshot, $asset) ?? $presentation->currentAsset($asset));
    }

    /** @param array<string, mixed>|null $snapshot */
    private function invoiceAsset(?array $snapshot, string $asset): ?string
    {
        if (! in_array($asset, ['logo', 'alternate-logo', 'signature', 'stamp'], true)) {
            abort(404);
        }

        $path = $snapshot['assets'][$asset] ?? null;

        return is_string($path) && str_starts_with($path, 'invoice-snapshots/') && ! str_contains($path, '..') && ! str_contains($path, '\\')
            ? $path
            : null;
    }

    private function serve(?string $path): Response
    {
        abort_if($path === null, 404);

        if (str_starts_with($path, 'public:')) {
            return redirect()->away(Storage::disk('public')->url(substr($path, 7)));
        }

        abort_unless(str_starts_with($path, 'invoice-assets/') || str_starts_with($path, 'invoice-snapshots/'), 404);
        abort_unless(Storage::disk('local')->exists($path), 404);

        $response = response()->file(Storage::disk('local')->path($path));
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
