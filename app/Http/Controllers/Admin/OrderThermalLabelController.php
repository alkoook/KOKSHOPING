<?php

namespace App\Http\Controllers\Admin;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderShippingManifestService;
use App\Services\OrderThermalLabelPdf;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class OrderThermalLabelController extends Controller
{
    public function __invoke(Request $request, OrderThermalLabelPdf $pdf, OrderShippingManifestService $manifests): View|Response
    {
        abort_unless($request->user()?->can('orders.view'), 403);
        $validated = $request->validate([
            'selected_ids' => ['required', 'array', 'min:1', 'max:500'],
            'selected_ids.*' => ['required', 'integer', 'distinct'],
            'format' => ['nullable', 'in:pdf'],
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

        if (($validated['format'] ?? null) === 'pdf') {
            try {
                $contents = $pdf->render($orders, $amountsDue);
            } catch (DomainException $exception) {
                abort(422, $exception->getMessage());
            }

            return response($contents, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="kokilo-order-receipts.pdf"',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return view('admin.orders.thermal-labels', ['orders' => $orders, 'amountsDue' => $amountsDue]);
    }
}
