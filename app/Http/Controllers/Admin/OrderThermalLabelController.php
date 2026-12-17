<?php

namespace App\Http\Controllers\Admin;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderThermalLabelPdf;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class OrderThermalLabelController extends Controller
{
    public function __invoke(Request $request, OrderThermalLabelPdf $pdf): View|Response
    {
        abort_unless($request->user()?->can('orders.view'), 403);
        $validated = $request->validate([
            'selected_ids' => ['required', 'array', 'min:1', 'max:500'],
            'selected_ids.*' => ['required', 'integer', 'distinct'],
            'format' => ['nullable', 'in:pdf'],
            'width' => ['nullable', 'integer', 'between:30,200'],
            'height' => ['nullable', 'integer', 'between:20,300'],
            'font' => ['nullable', 'numeric', 'between:6,12'],
            'offset_x' => ['nullable', 'numeric', 'between:-2,2'],
            'offset_y' => ['nullable', 'numeric', 'between:-2,2'],
        ]);
        $orders = Order::query()->whereKey($validated['selected_ids'])->where('status', OrderStatus::Confirmed)
            ->orderBy('id')->get();
        if ($orders->count() !== count($validated['selected_ids'])) {
            abort(422, 'يمكن طباعة ملصقات الطلبات المؤكدة فقط.');
        }

        $settings = [
            'width' => (int) ($validated['width'] ?? 40),
            'height' => (int) ($validated['height'] ?? 30),
            'font' => (float) ($validated['font'] ?? 6.5),
            'offset_x' => (float) ($validated['offset_x'] ?? 0),
            'offset_y' => (float) ($validated['offset_y'] ?? 0),
        ];

        if (($validated['format'] ?? null) === 'pdf') {
            try {
                $contents = $pdf->render($orders, $settings);
            } catch (DomainException $exception) {
                abort(422, $exception->getMessage());
            }

            return response($contents, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="kokilo-shipping-labels.pdf"',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return view('admin.orders.thermal-labels', ['orders' => $orders, 'settings' => $settings]);
    }
}
