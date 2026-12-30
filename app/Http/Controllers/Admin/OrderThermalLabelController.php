<?php

namespace App\Http\Controllers\Admin;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderShippingManifestService;
use App\Services\StorefrontSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class OrderThermalLabelController extends Controller
{
    public function __invoke(Request $request, OrderShippingManifestService $manifests, StorefrontSettings $settings): Response|RedirectResponse
    {
        abort_unless($request->user()?->can('orders.view'), 403);
        $validated = $request->validate([
            'selected_ids' => ['required', 'array', 'min:1', 'max:500'],
            'selected_ids.*' => ['required', 'integer', 'distinct'],
            'paper' => ['nullable', 'in:80'],
        ]);
        $printableStatuses = OrderStatus::printable();
        $selectedIds = array_values(array_unique(array_map('intval', $validated['selected_ids'])));
        $orders = Order::query()->with(['items', 'salesInvoice'])->whereKey($selectedIds)->whereIn('status', $printableStatuses)
            ->orderBy('id')->get();
        if ($orders->count() !== count($selectedIds)) {
            $selected = Order::query()->whereKey($selectedIds)->get(['id', 'order_number', 'status'])->keyBy('id');
            $ineligibleNumbers = [];
            foreach ($selectedIds as $id) {
                $order = $selected->get($id);
                if ($order === null || ! in_array($order->status, $printableStatuses, true)) {
                    $ineligibleNumbers[] = $order?->order_number ?? (string) $id;
                }
            }

            return redirect()->route('admin.orders.index')->with('warning', 'لا يمكن طباعة إيصالات الطلبات التالية لأن حالتها لا تسمح بذلك: '.implode('، ', $ineligibleNumbers).'.');
        }

        $amountsDue = $orders->mapWithKeys(fn (Order $order): array => [$order->id => $manifests->amountToCollect($order)])->all();

        $width = isset($validated['paper']) ? 80 : (int) $settings->getManaged('invoice.thermal_width', '80');
        if (! in_array($width, [58, 72, 80], true)) {
            $width = 80;
        }
        $margin = max(2, min(9, (int) $settings->getManaged('invoice.thermal_margin', '4')));
        $contentWidth = max(40, min($width - (2 * $margin), (int) $settings->getManaged('invoice.thermal_content_width', '72')));
        $font = max(8, min(14, (int) $settings->getManaged('invoice.thermal_font_size', '10')));

        return response()->view('admin.orders.thermal-labels', compact('orders', 'amountsDue', 'width', 'contentWidth', 'font'))
            ->header('Cache-Control', 'private, no-store');
    }
}
