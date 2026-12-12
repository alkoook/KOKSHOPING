<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DeliveryBatch;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class DeliveryLabelController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, DeliveryBatch $batch): View
    {
        abort_unless($request->user()?->can('delivery.view'), 403);
        $validated = $request->validate(['width' => ['nullable', 'in:58,72,80'], 'order' => ['nullable', 'integer']]);
        $batch->load(['assignments.order.items', 'assignments.order.salesInvoice']);
        if (isset($validated['order'])) {
            abort_unless($batch->assignments->contains('order_id', (int) $validated['order']), 404);
            $batch->setRelation('assignments', $batch->assignments->where('order_id', (int) $validated['order']));
        }

        return view('livewire.admin.delivery.labels', [
            'batch' => $batch,
            'paperWidth' => (int) ($validated['width'] ?? 80),
        ]);
    }
}
