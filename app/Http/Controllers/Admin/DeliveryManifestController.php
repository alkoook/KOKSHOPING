<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateReportExport;
use App\Models\BackgroundTask;
use App\Models\DeliveryBatch;
use App\Services\DeliveryManifestPdfService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DeliveryManifestController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, DeliveryBatch $batch, DeliveryManifestPdfService $manifests): Response|RedirectResponse
    {
        abort_unless($request->user()?->can('delivery.dispatch') || ($request->user()?->can('delivery.view') && $batch->courier->user_id === $request->user()?->id), 403);
        if ($batch->assignments()->count() > 30) {
            $version = $batch->assignments()->orderBy('id')->get(['status', 'outcome', 'reported_amount', 'confirmed_at', 'outcome_notes', 'updated_at'])->toJson();
            $hash = hash('sha256', 'delivery-manifest|'.$request->user()->id.'|'.$batch->id.'|'.$batch->updated_at?->timestamp.'|'.$version);
            $task = BackgroundTask::query()->firstOrCreate(['request_hash' => $hash], [
                'user_id' => $request->user()->id, 'kind' => 'delivery_manifest', 'format' => 'pdf',
                'status' => 'pending', 'parameters' => ['batch_id' => $batch->id],
            ]);
            if ($task->wasRecentlyCreated) {
                GenerateReportExport::dispatch($task->id);
            } elseif ($task->status === 'failed') {
                $task->update(['status' => 'pending', 'progress' => 0, 'error_message' => null, 'finished_at' => null]);
                GenerateReportExport::dispatch($task->id);
            }

            if ($request->user()->can('reports.view')) {
                return redirect()->route('admin.background-tasks.index');
            }
            if ($request->user()->can('delivery.dispatch')) {
                return redirect()->route('admin.delivery.batches.show', $batch);
            }

            return redirect()->route('courier.index');
        }

        return response($manifests->render($batch), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$batch->batch_number.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
