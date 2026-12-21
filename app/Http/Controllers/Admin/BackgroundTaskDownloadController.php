<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BackgroundTask;
use App\Models\DeliveryBatch;
use App\Services\ReportCenterService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BackgroundTaskDownloadController extends Controller
{
    public function __invoke(BackgroundTask $backgroundTask): StreamedResponse
    {
        $user = auth()->user();
        abort_unless($user !== null && $backgroundTask->user_id === $user->id, 403);
        if ($backgroundTask->kind === 'delivery_manifest') {
            $batch = DeliveryBatch::query()->with('courier')->find($backgroundTask->parameters['batch_id'] ?? null);
            abort_unless($batch !== null && ($user->can('delivery.dispatch') || ($user->can('delivery.view') && $batch->courier->user_id === $user->id)), 403);
        } elseif (in_array($backgroundTask->kind, ['orders_manifest', 'shipping_company_import'], true)) {
            abort_unless($user->can('orders.view'), 403);
        } elseif ($backgroundTask->kind === 'merchant_customer_debts') {
            abort_unless($user->can('customers.manage'), 403);
        } elseif ($backgroundTask->kind === 'merchant_supplier_debts') {
            abort_unless($user->can('suppliers.manage'), 403);
        } else {
            abort_unless($user->can('reports.view'), 403);
        }
        if (in_array($backgroundTask->kind, ['center:customers', 'center:receivables'], true)) {
            abort_unless(auth()->user()->can('customers.manage'), 403);
        }
        if (in_array($backgroundTask->kind, ['center:suppliers', 'center:payables'], true)) {
            abort_unless(auth()->user()->can('suppliers.manage'), 403);
        }
        abort_unless($backgroundTask->status === 'completed' && $backgroundTask->file_path
            && str_starts_with($backgroundTask->file_path, 'private/background-reports/')
            && ! str_contains($backgroundTask->file_path, '..') && Storage::disk('local')->exists($backgroundTask->file_path), 404);

        $format = pathinfo($backgroundTask->file_path, PATHINFO_EXTENSION);
        abort_unless(in_array($format, ['pdf', 'xlsx', 'zip'], true), 404);

        $reportName = $backgroundTask->kind === 'orders_manifest'
            ? 'كشف شحن الطلبات'
            : (str_starts_with($backgroundTask->kind, 'center:')
                ? (ReportCenterService::CATALOG[substr($backgroundTask->kind, 7)][0] ?? 'تقرير كوكيلو')
                : $backgroundTask->displayKind());
        $safeName = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '-', $reportName), '-');
        $filename = $safeName.'-'.$backgroundTask->created_at->format('Y-m-d').'-'.$backgroundTask->id.'.'.$format;

        return Storage::disk('local')->download($backgroundTask->file_path, $filename, [
            'Content-Type' => match ($format) {
                'pdf' => 'application/pdf',
                'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'zip' => 'application/zip',
            },
        ]);
    }
}
