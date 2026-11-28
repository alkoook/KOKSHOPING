<?php

namespace App\Services;

use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class InvoicePresentationService
{
    public function __construct(private StorefrontSettings $settings) {}

    /** @return array<string, mixed> */
    public function captureSales(SalesInvoice $invoice): array
    {
        return $this->capture('sales', $invoice->id, $this->seller(), $this->presentation(), $this->salesParty($invoice));
    }

    /** @return array<string, mixed> */
    public function capturePurchase(PurchaseInvoice $invoice): array
    {
        return $this->capture('purchases', $invoice->id, $this->seller(), $this->presentation(), $this->purchaseParty($invoice));
    }

    /** @return array<string, mixed> */
    public function dataForSales(SalesInvoice $invoice): array
    {
        return $this->viewData($invoice->presentation_snapshot, $this->seller(), $this->presentation(), $this->salesParty($invoice), 'sales', $invoice->id);
    }

    /** @return array<string, mixed> */
    public function dataForPurchase(PurchaseInvoice $invoice): array
    {
        return $this->viewData($invoice->presentation_snapshot, $this->seller(), $this->presentation(), $this->purchaseParty($invoice), 'purchases', $invoice->id);
    }

    /** @return array<string, mixed> */
    public function currentAsset(string $asset): ?string
    {
        $keys = [
            'logo' => 'invoice.logo_path',
            'alternate-logo' => 'invoice.alternate_logo_path',
            'signature' => 'invoice.signature_path',
            'stamp' => 'invoice.stamp_path',
        ];
        $key = $keys[$asset] ?? null;

        if ($key === null) {
            return null;
        }

        $path = $this->settings->getManaged($key);

        if (is_string($path) && str_starts_with($path, 'invoice-assets/') && ! str_contains($path, '..') && ! str_contains($path, '\\') && Storage::disk('local')->exists($path)) {
            return $path;
        }

        if ($asset === 'logo') {
            $brandPath = $this->settings->getManaged('brand.asset.primary_logo_path');

            if (is_string($brandPath) && str_starts_with($brandPath, 'brand/') && ! str_contains($brandPath, '..') && ! str_contains($brandPath, '\\') && Storage::disk('public')->exists($brandPath)) {
                return 'public:'.$brandPath;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $seller
     * @param  array<string, mixed>  $presentation
     * @param  array<string, mixed>  $party
     * @return array<string, mixed>
     */
    private function capture(string $type, int $id, array $seller, array $presentation, array $party): array
    {
        $assets = [];
        $assetDirectory = "invoice-snapshots/{$type}/{$id}";
        $includeSignature = $presentation['show_signature_stamp'];

        foreach (['logo', 'alternate-logo', 'signature', 'stamp'] as $asset) {
            if (($asset === 'alternate-logo' || $asset === 'signature' || $asset === 'stamp') && ! $includeSignature && $asset !== 'alternate-logo') {
                continue;
            }

            if ($asset === 'alternate-logo' && ! $presentation['show_logo']) {
                continue;
            }

            $source = $this->currentAsset($asset);

            if ($asset === 'logo' && ! $presentation['show_logo']) {
                continue;
            }

            if ($source === null) {
                continue;
            }

            $isPublic = str_starts_with($source, 'public:');
            $sourcePath = $isPublic ? substr($source, 7) : $source;
            $sourceDisk = Storage::disk($isPublic ? 'public' : 'local');
            $extension = strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION));
            $target = "{$assetDirectory}/{$asset}.{$extension}";
            $stream = $sourceDisk->readStream($sourcePath);

            if (! is_resource($stream)) {
                throw new RuntimeException('Unable to read an invoice presentation asset.');
            }

            try {
                if (! Storage::disk('local')->put($target, $stream)) {
                    throw new RuntimeException('Unable to preserve an invoice presentation asset.');
                }
            } finally {
                fclose($stream);
            }

            $assets[$asset] = $target;
        }

        return [
            'version' => 1,
            'captured_at' => now()->toIso8601String(),
            'seller' => $seller,
            'party' => $party,
            'presentation' => $presentation,
            'assets' => $assets,
        ];
    }

    /** @param array<string, mixed>|null $snapshot
     * @param  array<string, mixed>  $seller
     * @param  array<string, mixed>  $presentation
     * @param  array<string, mixed>  $party
     * @return array<string, mixed>
     */
    private function viewData(?array $snapshot, array $seller, array $presentation, array $party, string $type, int $id): array
    {
        $snapshot ??= [
            'seller' => $seller,
            'party' => $party,
            'presentation' => $presentation,
            'assets' => [],
        ];
        $snapshot['seller'] = $snapshot['seller'] ?? $seller;
        $snapshot['party'] = $snapshot['party'] ?? $party;
        $snapshot['presentation'] = $snapshot['presentation'] ?? $presentation;
        $urls = [];

        foreach (['logo', 'alternate-logo', 'signature', 'stamp'] as $asset) {
            if (! empty($snapshot['assets'][$asset])) {
                $urls[$asset] = route("admin.{$type}.document-assets", ['invoice' => $id, 'asset' => $asset]);
            } elseif ($snapshot['captured_at'] ?? false) {
                continue;
            } elseif (($current = $this->currentAsset($asset)) !== null) {
                $urls[$asset] = str_starts_with($current, 'public:')
                    ? Storage::disk('public')->url(substr($current, 7))
                    : route("admin.{$type}.document-assets", ['invoice' => $id, 'asset' => $asset]);
            }
        }

        return ['snapshot' => $snapshot, 'assetUrls' => $urls];
    }

    /** @return array<string, mixed> */
    private function seller(): array
    {
        $values = $this->settings->valuesForAdmin([
            'invoice.seller_name', 'invoice.seller_address', 'invoice.seller_phone', 'invoice.seller_email', 'invoice.seller_registration',
            'store.legal_name', 'store.phone', 'store.email', 'store.country', 'store.city', 'store.address', 'store.registration_number',
            'brand.name.ar', 'brand.name.en', 'store.name',
        ]);
        $address = trim(implode('، ', array_filter([
            $values['invoice.seller_address'] ?? $values['store.address'] ?? '',
            $values['store.city'] ?? '',
            $values['store.country'] ?? '',
        ])));

        return [
            'name' => $values['invoice.seller_name'] ?? $values['store.legal_name'] ?? $values['brand.name.ar'] ?? $values['brand.name.en'] ?? $values['store.name'] ?? 'KOKSHOPING',
            'address' => $address,
            'phone' => $values['invoice.seller_phone'] ?? $values['store.phone'] ?? '',
            'email' => $values['invoice.seller_email'] ?? $values['store.email'] ?? '',
            'registration' => $values['invoice.seller_registration'] ?? $values['store.registration_number'] ?? '',
        ];
    }

    /** @return array<string, mixed> */
    private function presentation(): array
    {
        $values = $this->settings->valuesForAdmin([
            'invoice.footer', 'invoice.terms', 'invoice.show_logo', 'invoice.show_seller', 'invoice.show_customer',
            'invoice.show_tax_registration', 'invoice.show_signature_stamp', 'invoice.date_format', 'invoice.number_format',
        ]);
        $enabled = static fn (string $key): bool => filter_var($values[$key] ?? '1', FILTER_VALIDATE_BOOL);

        return [
            'footer' => $values['invoice.footer'] ?? '',
            'terms' => $values['invoice.terms'] ?? '',
            'show_logo' => $enabled('invoice.show_logo'),
            'show_seller' => $enabled('invoice.show_seller'),
            'show_customer' => $enabled('invoice.show_customer'),
            'show_tax_registration' => $enabled('invoice.show_tax_registration'),
            'show_signature_stamp' => $enabled('invoice.show_signature_stamp'),
            'date_format' => in_array($values['invoice.date_format'] ?? '', ['Y-m-d', 'd/m/Y', 'd-m-Y'], true) ? $values['invoice.date_format'] : 'Y-m-d',
            'number_format' => ($values['invoice.number_format'] ?? 'western') === 'arabic' ? 'arabic' : 'western',
        ];
    }

    /** @return array<string, mixed> */
    private function salesParty(SalesInvoice $invoice): array
    {
        $invoice->loadMissing(['customer', 'order']);
        $order = $invoice->order;

        return [
            'name' => $invoice->customer?->name ?? $order?->customer_name ?? 'عميل نقدي',
            'phone' => $invoice->customer?->phone ?? $order?->customer_phone ?? '',
            'email' => $invoice->customer?->email ?? $order?->customer_email ?? '',
            'address' => $order?->shipping_address ?? '',
        ];
    }

    /** @return array<string, mixed> */
    private function purchaseParty(PurchaseInvoice $invoice): array
    {
        $invoice->loadMissing('supplier');

        return [
            'name' => $invoice->supplier?->name ?? '',
            'phone' => $invoice->supplier?->phone ?? '',
            'email' => $invoice->supplier?->email ?? '',
            'address' => $invoice->supplier?->address ?? '',
        ];
    }
}
