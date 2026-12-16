<?php

namespace App\Http\Controllers\Admin;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class OrderThermalLabelController extends Controller
{
    public function __invoke(Request $request): View
    {
        abort_unless($request->user()?->can('orders.view'), 403);
        $validated = $request->validate([
            'selected_ids' => ['required', 'array', 'min:1', 'max:500'],
            'selected_ids.*' => ['required', 'integer', 'distinct'],
        ]);
        $orders = Order::query()->whereKey($validated['selected_ids'])->where('status', OrderStatus::Confirmed)
            ->orderBy('id')->get();
        if ($orders->count() !== count($validated['selected_ids'])) {
            abort(422, 'يمكن طباعة ملصقات الطلبات المؤكدة فقط.');
        }

        return view('admin.orders.thermal-labels', ['orders' => $orders]);
    }
}
