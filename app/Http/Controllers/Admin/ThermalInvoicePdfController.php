<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Services\InvoicePresentationService;
use App\Services\PurchaseInvoiceAccountingService;
use App\Services\SalesInvoiceAccountingService;
use App\Services\StorefrontSettings;
use App\Services\ThermalPdfRenderer;
use DomainException;
use Symfony\Component\HttpFoundation\Response;

class ThermalInvoicePdfController extends Controller
{
    public function sales(SalesInvoice $invoice, InvoicePresentationService $presentation, SalesInvoiceAccountingService $accounting, ThermalPdfRenderer $renderer, StorefrontSettings $settings): Response
    {
        $invoice->load(['items', 'payments', 'returns']);
        $overview = $accounting->overview($invoice, auth()->user());

        return $this->pdf($invoice, null, $presentation->dataForSales($invoice), $overview['receivable']?->outstanding_amount, $renderer, $settings);
    }

    public function purchase(PurchaseInvoice $invoice, InvoicePresentationService $presentation, PurchaseInvoiceAccountingService $accounting, ThermalPdfRenderer $renderer, StorefrontSettings $settings): Response
    {
        $invoice->load(['items', 'payments', 'returns']);
        $overview = $accounting->overview($invoice, auth()->user());

        return $this->pdf($invoice, null, $presentation->dataForPurchase($invoice), $overview['payable']?->outstanding_amount, $renderer, $settings);
    }

    public function salesReturn(SalesInvoice $invoice, SalesReturn $return, InvoicePresentationService $presentation, ThermalPdfRenderer $renderer, StorefrontSettings $settings): Response
    {
        abort_unless($return->sales_invoice_id === $invoice->id, 404);
        $return->load('items.invoiceItem');

        return $this->pdf($invoice, $return, $presentation->dataForSales($invoice), null, $renderer, $settings);
    }

    public function purchaseReturn(PurchaseInvoice $invoice, PurchaseReturn $return, InvoicePresentationService $presentation, ThermalPdfRenderer $renderer, StorefrontSettings $settings): Response
    {
        abort_unless($return->purchase_invoice_id === $invoice->id, 404);
        $return->load('items.invoiceItem');

        return $this->pdf($invoice, $return, $presentation->dataForPurchase($invoice), null, $renderer, $settings);
    }

    private function pdf(SalesInvoice|PurchaseInvoice $invoice, SalesReturn|PurchaseReturn|null $return, array $presentation, ?string $outstanding, ThermalPdfRenderer $renderer, StorefrontSettings $settings): Response
    {
        $width = (int) $settings->getManaged('invoice.thermal_width', '80');
        if (! in_array($width, [80, 72, 58], true)) {
            $width = 80;
        }
        $margin = max(2, min(9, (int) $settings->getManaged('invoice.thermal_margin', '4')));
        $contentWidth = max(40, min($width - (2 * $margin), (int) $settings->getManaged('invoice.thermal_content_width', '72')));
        $margin = (int) floor(($width - $contentWidth) / 2);
        $font = max(8, min(14, (int) $settings->getManaged('invoice.thermal_font_size', '10')));
        $html = view('admin.invoices.thermal-pdf', compact('invoice', 'return', 'presentation', 'outstanding', 'font'))->render();
        try {
            $contents = $renderer->render($html, $width, $margin);
        } catch (DomainException $exception) {
            abort(422, $exception->getMessage());
        }

        return response($contents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="kokilo-thermal-document.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
