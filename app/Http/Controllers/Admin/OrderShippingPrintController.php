<?php

namespace App\Http\Controllers\Admin;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Services\OrderShippingManifestService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrderShippingPrintController extends Controller
{
    public function __invoke(Request $request, OrderShippingManifestService $manifests): View
    {
        abort_unless($request->user()?->can('orders.view'), 403);
        $validated = $request->validate([
            'filters' => ['nullable', 'array'],
            'filters.search' => ['nullable', 'string', 'max:120'],
            'filters.status' => ['nullable', Rule::enum(OrderStatus::class)],
            'filters.payment_status' => ['nullable', Rule::enum(PaymentStatus::class)],
            'filters.order_source' => ['nullable', 'in:storefront,facebook,instagram,whatsapp,phone,direct,other'],
            'filters.from' => ['nullable', 'date_format:Y-m-d'],
            'filters.to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:filters.from'],
            'filters.area_id' => ['nullable', 'integer', 'exists:shipping_areas,id'],
            'filters.shipping_method_id' => ['nullable', 'integer', 'exists:shipping_methods,id'],
            'selected_ids' => ['nullable', 'array', 'max:500'],
            'selected_ids.*' => ['integer', 'distinct'],
        ]);
        $filters = $validated['filters'] ?? [];
        $selectedIds = array_map('intval', $validated['selected_ids'] ?? []);

        return view('admin.orders.shipping-print', [
            'filters' => $filters,
            'summary' => $manifests->summary($filters, $selectedIds),
            'rows' => $manifests->rows($filters, $selectedIds),
            'generatedAt' => now()->timezone(config('app.business_timezone')),
        ]);
    }
}
