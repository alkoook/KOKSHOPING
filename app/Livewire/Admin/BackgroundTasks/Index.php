<?php

namespace App\Livewire\Admin\BackgroundTasks;

use App\Jobs\GenerateReportExport;
use App\Models\AccountingConfiguration;
use App\Models\BackgroundTask;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class Index extends Component
{
    public string $kind = 'sales';

    public string $format = 'xlsx';

    public string $dateFrom = '';

    public string $dateTo = '';

    public string $currency = 'USD';

    public function mount(): void
    {
        $this->dateFrom = now()->startOfMonth()->toDateString();
        $this->dateTo = now()->toDateString();
    }

    public function requestExport(): void
    {
        abort_unless(auth()->user()?->can('reports.view'), 403);
        $data = $this->validate([
            'kind' => ['required', 'in:sales,trial_balance,income_statement,balance_sheet,cash_flow,aging'],
            'format' => ['required', 'in:xlsx,pdf'],
            'dateFrom' => ['required', 'date'],
            'dateTo' => ['required', 'date', 'after_or_equal:dateFrom'],
            'currency' => ['required', 'alpha', 'size:3'],
        ]);
        $parameters = ['from' => $data['dateFrom'], 'to' => $data['dateTo'], 'currency' => strtoupper($data['currency'])];
        if (in_array($data['kind'], ['trial_balance', 'income_statement', 'balance_sheet', 'cash_flow'], true)) {
            $functionalCurrency = AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code');
            if ($functionalCurrency === null || $parameters['currency'] !== $functionalCurrency) {
                $this->addError('currency', 'يجب اختيار العملة الوظيفية المعتمدة للتقارير الدفترية.');

                return;
            }
        }
        $hash = hash('sha256', BackgroundTask::EXPORT_LAYOUT_VERSION.'|'.auth()->id().'|'.$data['kind'].'|'.$data['format'].'|'.json_encode($parameters).'|'.now()->toDateString());
        $task = BackgroundTask::query()->firstOrCreate(['request_hash' => $hash], [
            'user_id' => auth()->id(), 'kind' => $data['kind'], 'format' => $data['format'], 'status' => 'pending', 'parameters' => $parameters,
        ]);
        if ($task->wasRecentlyCreated) {
            GenerateReportExport::dispatch($task->id);
        }
        $this->dispatch('kok-toast', type: 'info', message: 'أُضيف التقرير إلى قائمة المهام.');
    }

    public function retry(int $taskId): void
    {
        $task = BackgroundTask::query()->where('user_id', auth()->id())->findOrFail($taskId);
        abort_unless(auth()->user()?->can('reports.view')
            || ($task->kind === 'orders_manifest' && auth()->user()?->can('orders.view'))
            || ($task->kind === 'merchant_customer_debts' && auth()->user()?->can('customers.manage'))
            || ($task->kind === 'merchant_supplier_debts' && auth()->user()?->can('suppliers.manage')), 403);
        abort_unless($task->status === 'failed', 422);
        $task->update(['status' => 'pending', 'progress' => 0, 'error_message' => null, 'finished_at' => null]);
        GenerateReportExport::dispatch($task->id);
        $this->dispatch('kok-toast', type: 'info', message: 'أُعيدت المهمة إلى الطابور.');
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->canAny(['reports.view', 'orders.view', 'customers.manage', 'suppliers.manage']), 403);

        return view('livewire.admin.background-tasks.index', [
            'tasks' => BackgroundTask::query()->where('user_id', auth()->id())->latest()->limit(30)->get(),
        ])->layout('layouts.app', ['title' => 'المهام الخلفية']);
    }
}
