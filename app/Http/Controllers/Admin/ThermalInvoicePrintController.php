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
use Illuminate\Http\Response;

class ThermalInvoicePrintController extends Controller
{
    public function sales(SalesInvoice $invoice, InvoicePresentationService $presentation, SalesInvoiceAccountingService $accounting, StorefrontSettings $settings): Response
    {
        $invoice->load(['items', 'payments', 'returns']);
        $overview = $accounting->overview($invoice, auth()->user());

        return $this->document($invoice, null, $presentation->dataForSales($invoice), $overview['receivable']?->outstanding_amount, $settings);
    }

    public function purchase(PurchaseInvoice $invoice, InvoicePresentationService $presentation, PurchaseInvoiceAccountingService $accounting, StorefrontSettings $settings): Response
    {
        $invoice->load(['items', 'payments', 'returns']);
        $overview = $accounting->overview($invoice, auth()->user());

        return $this->document($invoice, null, $presentation->dataForPurchase($invoice), $overview['payable']?->outstanding_amount, $settings);
    }

    public function salesReturn(SalesInvoice $invoice, SalesReturn $return, InvoicePresentationService $presentation, StorefrontSettings $settings): Response
    {
        abort_unless($return->sales_invoice_id === $invoice->id, 404);
        $return->load('items.invoiceItem');

        return $this->document($invoice, $return, $presentation->dataForSales($invoice), null, $settings);
    }

    public function purchaseReturn(PurchaseInvoice $invoice, PurchaseReturn $return, InvoicePresentationService $presentation, StorefrontSettings $settings): Response
    {
        abort_unless($return->purchase_invoice_id === $invoice->id, 404);
        $return->load('items.invoiceItem');

        return $this->document($invoice, $return, $presentation->dataForPurchase($invoice), null, $settings);
    }

    private function document(SalesInvoice|PurchaseInvoice $invoice, SalesReturn|PurchaseReturn|null $return, array $presentation, ?string $outstanding, StorefrontSettings $settings): Response
    {
        $width = (int) $settings->getManaged('invoice.thermal_width', '80');
        if (! in_array($width, [80, 72, 58], true)) {
            $width = 80;
        }
        $margin = max(2, min(9, (int) $settings->getManaged('invoice.thermal_margin', '4')));
        $contentWidth = max(40, min($width - (2 * $margin), (int) $settings->getManaged('invoice.thermal_content_width', '72')));
        $font = max(8, min(14, (int) $settings->getManaged('invoice.thermal_font_size', '10')));

        return response()->view('admin.invoices.thermal-print', compact('invoice', 'return', 'presentation', 'outstanding', 'font', 'width', 'contentWidth'))
            ->header('Cache-Control', 'private, no-store');
    }
}
