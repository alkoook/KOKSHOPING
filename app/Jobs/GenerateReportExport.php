<?php

namespace App\Jobs;

use App\Models\BackgroundTask;
use App\Models\DeliveryBatch;
use App\Models\User;
use App\Services\FinancialExportWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class GenerateReportExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 90;

    public array $backoff = [30, 120];

    public function __construct(public int $taskId)
    {
        $this->onQueue('exports');
        $this->afterCommit();
    }

    public function handle(FinancialExportWriter $writer): void
    {
        $task = BackgroundTask::query()->findOrFail($this->taskId);
        if ($task->status === 'completed') {
            return;
        }

        $task->update(['status' => 'running', 'attempts' => $this->attempts(), 'progress' => 5, 'error_message' => null]);
        try {
            $user = User::query()->find($task->user_id);
            $manifestBatch = $task->kind === 'delivery_manifest' ? DeliveryBatch::query()->with('courier')->find($task->parameters['batch_id'] ?? null) : null;
            $canExport = $task->kind === 'delivery_manifest'
                ? $manifestBatch !== null && ($user?->can('delivery.dispatch') || ($user?->can('delivery.view') && $manifestBatch->courier->user_id === $user?->id))
                : match ($task->kind) {
                    'orders_manifest', 'shipping_company_import' => $user?->can('orders.view'),
                    'merchant_customer_debts' => $user?->can('customers.manage'),
                    'merchant_supplier_debts' => $user?->can('suppliers.manage'),
                    default => $user?->can('reports.view'),
                };
            if (! $user?->is_active || ! $canExport
                || (in_array($task->kind, ['center:customers', 'center:receivables'], true) && ! $user->can('customers.manage'))
                || (in_array($task->kind, ['center:suppliers', 'center:payables'], true) && ! $user->can('suppliers.manage'))) {
                throw new \DomainException('لم تعد صلاحية تصدير التقرير متاحة لصاحب الطلب.');
            }
            $path = $writer->write($task, fn (int $progress) => $task->update(['progress' => $progress]));
            $task->update(['status' => 'completed', 'progress' => 100, 'file_path' => $path, 'finished_at' => now()]);
        } catch (Throwable $exception) {
            $task->update(['status' => 'pending', 'error_message' => 'تعذر إنشاء التقرير؛ ستُعاد المحاولة.']);
            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        BackgroundTask::query()->whereKey($this->taskId)->where('status', '!=', 'completed')->update([
            'status' => 'failed',
            'error_message' => 'فشل إنشاء التقرير بعد استنفاد المحاولات.',
            'finished_at' => now(),
        ]);
    }
}
